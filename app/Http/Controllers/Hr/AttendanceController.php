<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Hr\Attendance;
use App\Models\Hr\Department;
use App\Models\Hr\Designation;
use App\Models\Hr\Employee;
use App\Models\Hr\Holiday;
use App\Models\Hr\Leave;
use App\Services\AttendanceCalculationService;
use App\Services\PayrollCalculationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class AttendanceController extends Controller
{
    protected AttendanceCalculationService $attendanceCalculation;

    public function __construct(AttendanceCalculationService $attendanceCalculation)
    {
        $this->attendanceCalculation = $attendanceCalculation;
    }

    public function index(Request $request)
    {
        if (! auth()->user()->can('hr.attendance.view')) {
            abort(403, 'Unauthorized action.');
        }

        // Get filter values
        $selectedDate = $request->get('date', Carbon::today()->format('Y-m-d'));
        $selectedDepartment = $request->get('department_id');
        $selectedDesignation = $request->get('designation_id');
        $selectedStatus = $request->get('status');

        $today = Carbon::parse($selectedDate);
        $branchId = auth()->user()?->getBranchId();

        // Build query with filters
        $query = Employee::with(['department', 'designation', 'shift',
            'attendances' => function ($q) use ($selectedDate) {
                $q->whereDate('date', $selectedDate);
            },
            'leaves' => function ($q) use ($selectedDate) {
                $q->where('status', 'approved')
                    ->whereDate('start_date', '<=', $selectedDate)
                    ->whereDate('end_date', '>=', $selectedDate);
            },
        ])->where('status', 'active')->branchScoped($branchId);

        if ($selectedDepartment) {
            $query->where('department_id', $selectedDepartment);
        }

        if ($selectedDesignation) {
            $query->where('designation_id', $selectedDesignation);
        }

        if ($selectedStatus) {
            $query->whereHas('attendances', function ($q) use ($selectedDate, $selectedStatus) {
                $q->whereDate('date', $selectedDate);
                if ($selectedStatus == 'late') {
                    $q->where(function ($sq) {
                        $sq->where('status', 'late')
                            ->orWhere(function ($ssq) {
                                $ssq->where('status', 'present')->where('is_late', true);
                            });
                    });
                } elseif ($selectedStatus == 'present') {
                    $q->where('status', 'present')->where('is_late', false);
                } else {
                    $q->where('status', $selectedStatus);
                }
            });
        }

        $employees = $query->orderBy('first_name')->paginate(12)->withQueryString();

        // Calculate summary
        $allAttendances = Attendance::whereDate('date', $selectedDate)
            ->when($branchId, fn ($q) => $q->whereHas('employee', fn ($eq) => $eq->branchScoped($branchId)))
            ->get();
        $totalActiveEmployees = Employee::where('status', 'active')->branchScoped($branchId)->count();

        // 1. Present & Late (from key source: actual attendance records)
        $presentCount = $allAttendances->where('status', 'present')->where('is_late', false)->count();
        $lateCount = $allAttendances->filter(function ($a) {
            return $a->status == 'late' || ($a->status == 'present' && $a->is_late);
        })->count();

        // Get IDs of people who are physically here (present or late) so we don't count them as on leave
        $presentOrLateIds = $allAttendances->whereIn('status', ['present', 'late'])->pluck('employee_id')->values()->toArray();

        // 2. Leaves (from Leave model - source of truth for scheduled leaves)
        // We exclude anyone who is marked present/late today (they showed up despite leave)
        $leaveCount = Leave::where('status', 'approved')
            ->whereDate('start_date', '<=', $selectedDate)
            ->whereDate('end_date', '>=', $selectedDate)
            ->whereHas('employee', function ($q) use ($branchId) {
                $q->where('status', 'active')->branchScoped($branchId);
            })
            ->whereNotIn('employee_id', $presentOrLateIds)
            ->count();

        // 3. Weekly Off (New: Check who has their off day today)
        $dayName = strtolower($today->format('l'));
        $offDayCount = Employee::where('status', 'active')
            ->branchScoped($branchId)
            ->whereNotIn('id', $presentOrLateIds) // Didn't show up
            ->where(function($q) use ($dayName) {
                // MySQL find_in_set or like check for comma separated days
                $q->whereRaw('LOWER(weekly_off) LIKE ?', ["%{$dayName}%"])
                  ->orWhere(function($sq) use ($dayName) {
                      $sq->whereNull('weekly_off')->whereRaw('? = "sunday"', [$dayName]);
                  });
            })
            ->count();

        // 4. Absent
        // Anyone active who is not Present, Late, On Leave, or on Weekly Off
        $accountedForCount = $presentCount + $lateCount + $leaveCount + $offDayCount;
        $absentCount = max(0, $totalActiveEmployees - $accountedForCount);

        $summary = [
            'present' => $presentCount,
            'absent' => $absentCount,
            'late' => $lateCount,
            'leave' => $leaveCount,
            'off_day' => $offDayCount,
        ];

        $isHoliday = Holiday::isHoliday($today);
        $holiday = Holiday::getHoliday($today);

        // Get all active employees for modals/dropdowns scoped to the current branch
        $allActiveEmployees = Employee::with(['department', 'designation', 'shift'])
            ->where('status', 'active')
            ->branchScoped($branchId)
            ->orderBy('first_name')
            ->get();

        // Get departments and designations for filter dropdowns
        $departments = Department::orderBy('name')->get();
        $designations = Designation::orderBy('name')->get();

        return view('hr.attendance.index', compact(
            'employees', 'allActiveEmployees', 'today', 'isHoliday', 'holiday',
            'departments', 'designations', 'summary',
            'selectedDate', 'selectedDepartment', 'selectedDesignation', 'selectedStatus'
        ));
    }

    public function store(Request $request)
    {
        if (! auth()->user()->can('hr.attendance.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'attendance' => 'required|array',
            'attendance.*.status' => 'nullable|in:present,absent,late,leave',
            'attendance.*.clock_in' => 'nullable|date_format:H:i',
            'attendance.*.clock_out' => 'nullable|date_format:H:i',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $attendanceDate = $request->input('date', 'today');
            $dateParsed = Carbon::parse($attendanceDate);

            // Optimization: Fetch all needed employees with shifts in one query
            $empIds = array_keys($request->attendance);
            \Log::info('Manual Attendance Save Request', ['count' => count($request->attendance), 'data' => $request->attendance]);
            $employees = Employee::with('shift')->whereIn('id', $empIds)->get()->keyBy('id');
            // Get global punch gap for reference if needed (though mostly for UI/pull)
            // $punchGap = \App\Models\Hr\HrSetting::getPunchGapMinutes();

            foreach ($request->attendance as $empId => $data) {
                // ONLY process if the row was explicitly touched by HR (is_dirty == 1)
                $isDirty = isset($data['is_dirty']) && $data['is_dirty'] == '1';

                if ($isDirty) {
                    $employee = $employees[$empId] ?? null;
                    if (! $employee) {
                        continue;
                    }

                    // Prepare update data
                    $updateData = [];
                    if (isset($data['status'])) {
                        $updateData['status'] = $data['status'];
                    }

                    // We need to handle potential nulls if they select "empty" time
                    $clockIn = $data['clock_in'] ?? null;
                    $clockOut = $data['clock_out'] ?? null;
                    $shiftStart = $employee->getStartTime();
                    $shiftEnd = $employee->getEndTime();
                    $graceMinutes = $employee->getGraceMinutes();

                    $updateData['clock_in'] = $clockIn;
                    $updateData['clock_out'] = $clockOut;

                    // IMPORTANT: Update standard check_in_time/check_out_time timestamps
                    // because the View and Biometric Service rely on these.
                    if ($clockIn) {
                        $updateData['check_in_time'] = Carbon::parse($dateParsed->format('Y-m-d').' '.$clockIn)->toDateTimeString();
                        $updateData['check_in_location'] = 'Manual (HR)';
                    } else {
                        $updateData['check_in_time'] = null;
                    }

                    if ($clockOut) {
                        $checkOutAt = Carbon::parse($dateParsed->format('Y-m-d').' '.$clockOut);
                        if ($clockIn && Carbon::parse($clockOut)->lessThan(Carbon::parse($clockIn))
                            && $this->attendanceCalculation->isOvernightShift($shiftStart, $shiftEnd)) {
                            $checkOutAt->addDay();
                        }
                        $updateData['check_out_time'] = $checkOutAt->toDateTimeString();
                        $updateData['check_out_location'] = 'Manual (HR)';
                    } else {
                        $updateData['check_out_time'] = null;
                    }

                    // --- Recalculation Logic ---
                    $isLate = false;
                    $lateMinutes = 0;
                    $isEarlyLeave = false;
                    $earlyLeaveMinutes = 0;
                    $totalHours = 0;

                    // Create full Carbon instances for comparison
                    // Note: We use the attendance date provided in request
                    $shiftStartDt = Carbon::parse($dateParsed->format('Y-m-d').' '.Carbon::parse($shiftStart)->format('H:i:s'));
                    $shiftEndDt = Carbon::parse($dateParsed->format('Y-m-d').' '.Carbon::parse($shiftEnd)->format('H:i:s'));
                    if ($shiftEndDt->lessThanOrEqualTo($shiftStartDt)) {
                        $shiftEndDt->addDay();
                    }

                    // 1. Calculate Late & Early In
                    $isEarlyIn = false;
                    $earlyInMinutes = 0;

                    if ($clockIn && ! empty($clockIn)) {
                        $checkInDt = Carbon::parse($dateParsed->format('Y-m-d').' '.$clockIn);
                        $lateMinutes = $this->attendanceCalculation->calculateLateMinutes(
                            $checkInDt,
                            $shiftStartDt,
                            $graceMinutes,
                            $shiftEnd
                        );

                        $newStatus = 'present'; // Default to present if checked in

                        if ($lateMinutes > 0) {
                            $isLate = true;
                            $newStatus = 'late';
                        } elseif ($checkInDt->lt($shiftStartDt)) {
                            $isEarlyIn = true;
                            $earlyInMinutes = (int) $checkInDt->diffInMinutes($shiftStartDt, true);
                        }

                        // Only update status if the user didn't explicitly set it to something else (like 'leave' via input)
                        if (! isset($data['status'])) {
                            $updateData['status'] = $newStatus;
                        } elseif ($data['status'] == 'present' && $newStatus == 'late') {
                            $updateData['status'] = 'late';
                        }
                    }

                    // 2. Calculate Early Leave
                    if ($clockOut && ! empty($clockOut)) {
                        $checkOutDt = Carbon::parse($dateParsed->format('Y-m-d').' '.$clockOut);
                        if ($clockIn && $clockOut < $clockIn && $shiftEnd < $shiftStart) {
                            $checkOutDt->addDay();
                        }

                        if ($checkOutDt->lt($shiftEndDt)) {
                            $isEarlyLeave = true;
                            $earlyLeaveMinutes = $this->attendanceCalculation->calculateEarlyDepartureMinutes($checkOutDt, $shiftEndDt);
                        }
                    }

                    // 3. Calculate Total Hours
                    if (! empty($clockIn) && ! empty($clockOut)) {
                        $totalHours = $this->attendanceCalculation->calculateWorkingHours($clockIn, $clockOut, $shiftStart, $shiftEnd);
                    }

                    // Handle 'Absent' Override - But Check for Leave First
                    if (isset($data['status']) && $data['status'] == 'absent') {
                        // Check if employee has approved leave on this date
                        if (Leave::hasApprovedLeave($empId, $dateParsed)) {
                            // Cannot mark absent - employee has approved leave
                            $leave = Leave::getApprovedLeave($empId, $dateParsed);

                            return response()->json([
                                'error' => "Cannot mark {$employee->full_name} as absent. Employee has approved {$leave->leave_type} leave from ".
                                          Carbon::parse($leave->start_date)->format('M d').' to '.
                                          Carbon::parse($leave->end_date)->format('M d, Y').'.',
                            ], 422);
                        }

                        $updateData['clock_in'] = null;
                        $updateData['clock_out'] = null;
                        $updateData['check_in_time'] = null;
                        $updateData['check_out_time'] = null;
                        $isLate = false;
                        $lateMinutes = 0;
                        $isEarlyIn = false;
                        $earlyInMinutes = 0;
                        $isEarlyLeave = false;
                        $earlyLeaveMinutes = 0;
                        $totalHours = 0;
                    }

                    // Check if employee has approved leave (auto-set to leave status)
                    if (Leave::hasApprovedLeave($empId, $dateParsed) && (! isset($data['status']) || $data['status'] != 'leave')) {
                        // If employee has leave but HR hasn't explicitly set it, auto-set to leave
                        if (! isset($data['clock_in']) && ! isset($data['clock_out'])) {
                            $updateData['status'] = 'leave';
                        }
                    }

                    $updateData['is_late'] = $isLate;
                    $updateData['late_minutes'] = $lateMinutes;
                    $updateData['is_early_in'] = $isEarlyIn;
                    $updateData['early_in_minutes'] = $earlyInMinutes;
                    $updateData['is_early_leave'] = $isEarlyLeave;
                    $updateData['early_leave_minutes'] = $earlyLeaveMinutes;
                    $updateData['total_hours'] = $totalHours;

                    // Perform Update
                    $attendanceRecord = Attendance::updateOrCreate(
                        ['employee_id' => $empId, 'date' => $dateParsed->format('Y-m-d')],
                        $updateData
                    );

                    // Auto-generate daily payroll if checkout time was added
                    if (! empty($clockOut) && $attendanceRecord) {
                        $this->autoGenerateDailyPayroll($employee, $attendanceRecord);
                    }
                }
            }

            return response()->json([
                'success' => 'Attendance updated successfully.',
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Show the attendance kiosk page
     */
    public function kiosk()
    {
        if (! auth()->user()->can('hr.attendance.create')) {
            abort(403, 'Unauthorized action.');
        }

        return view('hr.attendance.kiosk');
    }

    /**
     * Mark attendance via kiosk (with photo and face verification)
     */
    public function markAttendance(Request $request)
    {
        if (! auth()->user()->can('hr.attendance.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'type' => 'required|in:check_in,check_out',
            'photo' => 'nullable|string',
            'face_descriptor' => 'required|array', // Face descriptor for verification
            'face_descriptor.*' => 'numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $type = $request->input('type'); // 'check_in' or 'check_out'
        $photo = $request->input('photo');
        $faceDescriptor = $request->input('face_descriptor');

        // Validate descriptor format
        $faceService = app(\App\Services\FaceRecognitionService::class);
        if (! $faceService->isValidDescriptor($faceDescriptor)) {
            return response()->json([
                'error' => 'Invalid face descriptor format.',
            ], 422);
        }

        // Find matching employee by comparing face descriptor
        $similarFaces = $faceService->findSimilarFaces($faceDescriptor, 0.5); // Slightly looser threshold for attendance

        if (empty($similarFaces)) {
            return response()->json([
                'error' => 'Face not recognized. Please register your face first.',
                'code' => 'face_not_recognized',
            ], 404);
        }

        // Get the best match (first in array, already sorted by distance)
        $bestMatch = $similarFaces[0];
        $employee = $bestMatch['employee'];
        $similarityPercentage = $bestMatch['similarity_percentage'];

        // Additional verification: ensure similarity is high enough
        if ($bestMatch['distance'] > 0.5) {
            return response()->json([
                'error' => 'Face verification failed. Similarity too low.',
                'code' => 'verification_failed',
                'similarity' => $similarityPercentage,
            ], 403);
        }

        // Log verification for audit
        \Illuminate\Support\Facades\Log::info('Face verification for attendance', [
            'employee_id' => $employee->id,
            'employee_name' => $employee->full_name,
            'similarity_percentage' => $similarityPercentage,
            'distance' => $bestMatch['distance'],
            'type' => $type,
        ]);

        try {
            // Employee is already loaded with relationships from face matching
            $employee->load(['department', 'shift']);
            $today = Carbon::today();
            $now = Carbon::now();

            // Check if today is a holiday for this employee
            if (Holiday::isHoliday($today, $employee->id)) {
                $holiday = Holiday::getHoliday($today, $employee->id);

                return response()->json([
                    'error' => 'Today is a holiday: '.$holiday->name,
                ]);
            }

            // 1. Check for any OPEN session (Check-in without Check-out) - supports overnight
            $lastOpenAttendance = Attendance::where('employee_id', $employee->id)
                ->whereNotNull('check_in_time')
                ->whereNull('check_out_time')
                ->latest('date')
                ->first();

            $attendance = null;

            if ($type === 'check_out') {
                if ($lastOpenAttendance) {
                    // Check out from the OPEN session (even if it's from yesterday)
                    $attendance = $lastOpenAttendance;
                } else {
                    return response()->json(['error' => 'Please check in first before checking out']);
                }
            } else {
                // Check In
                if ($lastOpenAttendance) {
                     return response()->json([
                        'error' => 'Already checked in at ' . Carbon::parse($lastOpenAttendance->check_in_time)->format('M d, h:i A'),
                    ]);
                }
                
                // Create NEW session for Today
                $attendance = Attendance::firstOrNew([
                    'employee_id' => $employee->id,
                    'date' => $today->format('Y-m-d'),
                ]);
            }
            
            // Re-fetch date from attendance record (might be yesterday)
            // Use this $attendanceDate for all shift calculations instead of $today
            $attendanceDate = Carbon::parse($attendance->date);

            // Save photo
            $photoPath = null;
            if ($photo) {
                $photoData = explode(',', $photo);
                if (count($photoData) > 1) {
                    $imageData = base64_decode($photoData[1]);
                    $fileName = 'attendance_'.$employee->id.'_'.$type.'_'.time().'.jpg';
                    $path = 'uploads/attendance/'.date('Y/m/');

                    if (! file_exists(public_path($path))) {
                        mkdir(public_path($path), 0755, true);
                    }
                    file_put_contents(public_path($path.$fileName), $imageData);
                    $photoPath = $path.$fileName;
                }
            }

            $isLate = false;
            $lateMinutes = 0;
            $isEarlyLeave = false;
            $earlyLeaveMinutes = 0;

            if ($type === 'check_in') {
                // Check if already checked in
                if ($attendance->check_in_time) {
                    return response()->json([
                        'error' => 'Already checked in at '.Carbon::parse($attendance->check_in_time)->format('h:i A'),
                    ]);
                }

                // Start - Late Check Restriction
                $shiftEndForCheck = $employee->getEndTime();
                $shiftLabel = $employee->custom_end_time ? 'Custom Shift' : 'Shift';
                
                // Parse Shift End relative to attendance date
                $shiftEndTimeForCheck = Carbon::parse($attendanceDate->format('Y-m-d').' '.Carbon::parse($shiftEndForCheck)->format('H:i:s'));
                
                // Handle Overnight Shift End (if end < start)
                $sStart = $employee->getStartTime();
                if ($shiftEndForCheck < $sStart) {
                     $shiftEndTimeForCheck->addDay();
                }

                if ($now->gt($shiftEndTimeForCheck)) {
                    // Force check-in not allowed after shift end
                    return response()->json([
                        'error' => "Cannot check in. Your {$shiftLabel} ended at ".$shiftEndTimeForCheck->format('h:i A'),
                    ]);
                }
                // End - Late Check Restriction

                $attendance->check_in_time = $now->toDateTimeString();
                $attendance->check_in_photo = $photoPath;
                $attendance->status = 'present';

                // Check if late
                $shiftStart = $employee->getStartTime();
                $graceMinutes = $employee->getGraceMinutes();
                // Parse specifically for ATTENDANCE DATE
                $lateMinutes = $this->attendanceCalculation->calculateLateMinutes(
                    $now,
                    $shiftStart,
                    $graceMinutes,
                    $employee->getEndTime()
                );

                if ($lateMinutes > 0) {
                    $isLate = true;
                    $attendance->is_late = true;
                    $attendance->late_minutes = $lateMinutes;
                    $attendance->status = 'late';
                }
            } else {
                // Check out
                if (! $attendance->check_in_time) {
                    return response()->json([
                        'error' => 'Please check in first before checking out',
                    ]);
                }

                if ($attendance->check_out_time) {
                    return response()->json([
                        'error' => 'Already checked out today at '.Carbon::parse($attendance->check_out_time)->format('h:i A'),
                    ]);
                }

                $attendance->check_out_time = $now->toDateTimeString();
                $attendance->check_out_photo = $photoPath;

                // Calculate total hours
                $checkIn = Carbon::parse($attendance->check_in_time);
                $checkOut = Carbon::parse($attendance->check_out_time);
                $attendance->total_hours = $this->attendanceCalculation->calculateWorkingHours(
                    $checkIn,
                    $checkOut,
                    $employee->getStartTime(),
                    $employee->getEndTime()
                );

                // Check if early leave
                $shiftEnd = $employee->getEndTime();
                // Parse specificially for ATTENDANCE DATE
                $shiftEndTime = Carbon::parse($attendanceDate->format('Y-m-d').' '.Carbon::parse($shiftEnd)->format('H:i:s'));
                
                // Handle Overnight Shift End (if end < start)
                $sStart = $employee->getStartTime();
                if ($shiftEnd < $sStart) {
                     $shiftEndTime->addDay();
                }

                if ($now->lt($shiftEndTime)) {
                    $isEarlyLeave = true;
                    $earlyLeaveMinutes = $this->attendanceCalculation->calculateEarlyDepartureMinutes($now, $shiftEndTime);
                    $attendance->is_early_leave = true;
                    $attendance->early_leave_minutes = $earlyLeaveMinutes;
                }
            }
        } catch (\Exception $e) {
            return response()->json(['error' => 'Server Error: '.$e->getMessage()], 400);
        }

        $attendance->save();

        // Auto-generate daily payroll when checking out
        if ($type === 'check_out') {
            $this->autoGenerateDailyPayroll($employee, $attendance);
        }

        return response()->json([
            'success' => true,
            'message' => $type === 'check_in' ?
                'Check-in recorded at '.$now->format('h:i A') :
                'Check-out recorded at '.$now->format('h:i A'),
            'is_late' => $isLate,
            'late_minutes' => $lateMinutes,
            'is_early_leave' => $isEarlyLeave,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'total_hours' => $attendance->total_hours,
            'employee' => [
                'name' => $employee->full_name,
                'department' => $employee->department->name ?? 'N/A',
                'photo' => $employee->face_photo ? asset($employee->face_photo) : null,
            ],
        ]);
    }

    /**
     * Show my attendance page (for logged-in users)
     */
    public function myAttendance()
    {
        $user = auth()->user();
        $employee = Employee::where('user_id', $user->id)->with(['department', 'designation', 'shift'])->first();

        $attendance = null;
        $requiresLocation = false;

        if ($employee) {
            $attendance = Attendance::where('employee_id', $employee->id)
                ->whereDate('date', Carbon::today())
                ->first();

            // Check if employee's designation requires location
            $requiresLocation = $employee->designation && $employee->designation->requires_location;
        }

        return view('hr.attendance.my-attendance', compact('employee', 'attendance', 'requiresLocation'));
    }

    /**
     * Mark my own attendance
     */
    public function markMyAttendance(Request $request)
    {
        try {
            $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
                'type' => 'required|in:check_in,check_out',
                'photo' => 'nullable|string',
                'latitude' => 'nullable|numeric',
                'longitude' => 'nullable|numeric',
            ]);

            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }

            $user = auth()->user();
            $employee = Employee::where('user_id', $user->id)->with(['shift', 'designation'])->first();

            if (! $employee) {
                return response()->json(['error' => 'No employee profile found for your account'], 400);
            }

            // Face Verification
            $faceDescriptor = $request->input('face_descriptor');
            if ($faceDescriptor) {
                $faceService = app(\App\Services\FaceRecognitionService::class);

                // Validate descriptor format
                if (! $faceService->isValidDescriptor($faceDescriptor)) {
                    return response()->json(['error' => 'Invalid face descriptor format.'], 422);
                }

                // Verify face against employee's registered face
                $verificationResult = $faceService->verifyFaceForEmployee($faceDescriptor, $employee->id);

                if (! $verificationResult['verified']) {
                    return response()->json([
                        'error' => 'Face verification failed.',
                        'similarity' => $verificationResult['similarity_percentage'],
                        'message' => 'Face does not match your registered profile.',
                    ], 403);
                }

                // Log successful verification
                \Log::info('Self-attendance face verified', [
                    'employee_id' => $employee->id,
                    'similarity' => $verificationResult['similarity_percentage'],
                ]);
            } else {
                // Determine if face verification is mandatory (optional config check could go here)
                // For now, we'll enforce it if the employee has a face registered
                if ($employee->hasFaceRegistered()) {
                    return response()->json(['error' => 'Face verification required.'], 422);
                }
            }

            $type = $request->input('type');
            $today = Carbon::today();
            $now = Carbon::now();

            // Check if today is a holiday for this employee
            if (Holiday::isHoliday($today, $employee->id)) {
                $holiday = Holiday::getHoliday($today, $employee->id);

                return response()->json([
                    'error' => 'Today is a holiday: '.$holiday->name,
                ]);
            }

            // Get or create today's attendance
            $attendance = Attendance::firstOrNew([
                'employee_id' => $employee->id,
                'date' => $today->format('Y-m-d'),
            ]);

            // Save photo if provided
            $photoPath = null;
            $photo = $request->input('photo');
            if ($photo) {
                $photoData = explode(',', $photo);
                if (count($photoData) > 1) {
                    $imageData = base64_decode($photoData[1]);
                    $fileName = 'my_attendance_'.$employee->id.'_'.$type.'_'.time().'.jpg';
                    $path = 'uploads/attendance/'.date('Y/m/');

                    if (! file_exists(public_path($path))) {
                        mkdir(public_path($path), 0755, true);
                    }
                    file_put_contents(public_path($path.$fileName), $imageData);
                    $photoPath = $path.$fileName;
                }
            }
            // Get location data
            $latitude = $request->input('latitude');
            $longitude = $request->input('longitude');
            $locationName = null;

            // Check if employee's designation requires location
            $requiresLocation = $employee->designation && $employee->designation->requires_location;

            if ($requiresLocation) {
                // Location is mandatory for this designation
                if (! $latitude || ! $longitude) {
                    return response()->json([
                        'error' => 'Location is required for your designation. Please enable GPS and try again.',
                    ]);
                }
                $locationName = $this->getLocationName($latitude, $longitude);
            } else {
                // Location is optional, default to "On-Site" if not provided
                if ($latitude && $longitude) {
                    $locationName = $this->getLocationName($latitude, $longitude);
                } else {
                    $locationName = 'On-Site';
                    $latitude = null;
                    $longitude = null;
                }
            }

            if ($type === 'check_in') {
                if ($attendance->check_in_time) {
                    return response()->json([
                        'error' => 'Already checked in today at '.Carbon::parse($attendance->check_in_time)->format('h:i A'),
                    ]);
                }

                // Start - Late Check Restriction
                $shiftEndForCheck = $employee->getEndTime();
                $shiftLabel = $employee->custom_end_time ? 'Custom Shift' : 'Shift';
                $shiftEndTimeForCheck = Carbon::parse($today->format('Y-m-d').' '.Carbon::parse($shiftEndForCheck)->format('H:i:s'));

                if ($now->gt($shiftEndTimeForCheck)) {
                    return response()->json([
                        'error' => "Cannot check in. Your {$shiftLabel} ended at ".$shiftEndTimeForCheck->format('h:i A'),
                    ]);
                }
                // End - Late Check Restriction

                $attendance->check_in_time = $now->format('H:i:s');
                $attendance->check_in_photo = $photoPath;
                $attendance->check_in_latitude = $latitude;
                $attendance->check_in_longitude = $longitude;
                $attendance->check_in_location = $locationName;
                $attendance->status = 'present';

                // Check if late
                $shiftStart = $employee->getStartTime();
                $graceMinutes = $employee->getGraceMinutes();
                $lateMinutes = $this->attendanceCalculation->calculateLateMinutes(
                    $now,
                    $shiftStart,
                    $graceMinutes,
                    $employee->getEndTime()
                );

                if ($lateMinutes > 0) {
                    $attendance->is_late = true;
                    $attendance->late_minutes = $lateMinutes;
                    $attendance->status = 'late';
                }
            } else {
                if (! $attendance->check_in_time) {
                    return response()->json([
                        'error' => 'Please check in first before checking out',
                    ]);
                }

                if ($attendance->check_out_time) {
                    return response()->json([
                        'error' => 'Already checked out today at '.Carbon::parse($attendance->check_out_time)->format('h:i A'),
                    ]);
                }

                $attendance->check_out_time = $now->format('H:i:s');
                $attendance->check_out_photo = $photoPath;
                $attendance->check_out_latitude = $latitude;
                $attendance->check_out_longitude = $longitude;
                $attendance->check_out_location = $locationName;

                // Calculate total hours
                $checkIn = Carbon::parse($attendance->check_in_time);
                $checkOut = Carbon::parse($attendance->check_out_time);
                $attendance->total_hours = $this->attendanceCalculation->calculateWorkingHours(
                    $checkIn,
                    $checkOut,
                    $employee->getStartTime(),
                    $employee->getEndTime()
                );

                // Check if early leave
                $shiftEnd = $employee->getEndTime();
                $earlyLeaveMinutes = $this->attendanceCalculation->calculateEarlyDepartureMinutes(
                    $now,
                    $shiftEnd,
                    $employee->getStartTime()
                );
                if ($earlyLeaveMinutes > 0) {
                    $attendance->is_early_leave = true;
                    $attendance->early_leave_minutes = $earlyLeaveMinutes;
                }
            }

            $attendance->save();

            // Auto-generate daily payroll when checking out
            if ($type === 'check_out') {
                $this->autoGenerateDailyPayroll($employee, $attendance);
            }

            return response()->json([
                'success' => true,
                'message' => $type === 'check_in' ?
                    'Checked in at '.$now->format('h:i A') :
                    'Checked out at '.$now->format('h:i A').'. Total: '.$attendance->total_hours.' hrs',
                'location' => $locationName,
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Server Error: '.$e->getMessage()], 400);
        }
    }

    /**
     * Get location name from coordinates using OpenStreetMap
     */
    /**
     * Get location name from coordinates using OpenStreetMap
     */
    private function getLocationName($latitude, $longitude)
    {
        try {
            // Increase zoom to 18 for street-level precision
            $url = "https://nominatim.openstreetmap.org/reverse?format=json&lat={$latitude}&lon={$longitude}&zoom=18&addressdetails=1";

            $opts = [
                'http' => [
                    'method' => 'GET',
                    'header' => 'User-Agent: AttendanceApp/1.0',
                ],
            ];
            $context = stream_context_create($opts);
            $response = @file_get_contents($url, false, $context);

            if ($response) {
                $data = json_decode($response, true);
                if (isset($data['address'])) {
                    $address = $data['address'];
                    $parts = [];

                    // 1. Precise Location (Building/Street)
                    if (isset($address['amenity'])) $parts[] = $address['amenity'];
                    if (isset($address['house_number'])) $parts[] = $address['house_number'];
                    if (isset($address['road'])) $parts[] = $address['road'];
                   
                    // 2. Colony / Neighbourhood (Specific Area)
                    if (isset($address['neighbourhood'])) $parts[] = $address['neighbourhood'];
                    if (isset($address['residential'])) $parts[] = $address['residential'];
                    
                    // 3. Major Area / Suburb
                    if (isset($address['suburb'])) $parts[] = $address['suburb'];
                    if (isset($address['city_district'])) $parts[] = $address['city_district'];

                    // 4. City / Town
                    if (isset($address['city'])) {
                        $parts[] = $address['city'];
                    } elseif (isset($address['town'])) {
                        $parts[] = $address['town'];
                    } elseif (isset($address['village'])) {
                        $parts[] = $address['village'];
                    } elseif (isset($address['county'])) {
                         $parts[] = $address['county'];
                    }
                    
                    // Filter duplicates (e.g. if suburb name equals city name)
                    $parts = array_unique($parts);
                    
                    if (empty($parts)) {
                        return $data['display_name'] ?? 'Unknown Location';
                    }

                    return implode(', ', $parts);
                }
            }
        } catch (\Exception $e) {
            \Log::error('Geocoding error: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Pull attendance from all devices
     */
    public function pullFromDevices()
    {
        if (! auth()->user()->can('hr.biometric.devices.edit')) {
            \Log::warning('Unauthorized pull attendance attempt by user '.auth()->id());
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        try {
            \Log::info('Pull Attendance: Starting pull from devices by user '.auth()->id());
            
            $devices = \App\Models\BiometricDevice::where('is_active', true)->get();
            
            if ($devices->isEmpty()) {
                \Log::warning('Pull Attendance: No active biometric devices found');
                return response()->json([
                    'success' => false,
                    'error' => 'No active biometric devices configured. Please add and activate at least one device.',
                ], 400);
            }
            
            \Log::info("Pull Attendance: Found {$devices->count()} active device(s)");
            
            $syncService = app(\App\Services\BiometricSyncService::class);

            $results = [
                'created' => 0,
                'duplicates' => 0,
                'failed' => 0,
                'skipped' => 0,
            ];
            
            $deviceErrors = [];

            foreach ($devices as $device) {
                try {
                    \Log::info("Pull Attendance: Processing device '{$device->name}' (ID: {$device->id})");
                    $result = $syncService->pullAttendanceFromDevice($device);
                    
                    $results['created'] += $result['created'] ?? 0;
                    $results['duplicates'] += $result['duplicates'] ?? 0;
                    $results['failed'] += $result['failed'] ?? 0;
                    $results['skipped'] += $result['skipped'] ?? 0;
                    
                    \Log::info("Pull Attendance: Device '{$device->name}' - Created: {$result['created']}, Duplicates: {$result['duplicates']}, Skipped: {$result['skipped']}");
                    
                } catch (\Exception $e) {
                    \Log::error("Pull Attendance: Failed for device '{$device->name}': ".$e->getMessage());
                    $deviceErrors[] = "{$device->name}: {$e->getMessage()}";
                    $results['failed']++;
                }
            }

            $message = "Pulled logs from {$devices->count()} device(s). ";
            $message .= "Created: {$results['created']}, ";
            $message .= "Duplicates: {$results['duplicates']}, ";
            $message .= "Skipped: {$results['skipped']}";
            
            if (!empty($deviceErrors)) {
                $message .= ". Errors: " . implode('; ', $deviceErrors);
            }
            
            \Log::info("Pull Attendance: Completed - $message");

            return response()->json([
                'success' => true,
                'message' => $message,
                'results' => $results,
                'device_errors' => $deviceErrors,
            ]);

        } catch (\Exception $e) {
            \Log::error('Pull Attendance: Critical error - '.$e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'error' => 'Failed to pull attendance: ' . $e->getMessage(),
                'details' => config('app.debug') ? $e->getTraceAsString() : null,
            ], 500);
        }
    }

    /**
     * Auto-generate or update daily payroll when employee checks out
     */
    private function autoGenerateDailyPayroll($employee, $attendance)
    {
        try {
            // Check if employee uses daily wages
            $employee->load('salaryStructure');

            if (! $employee->salaryStructure || ! $employee->salaryStructure->use_daily_wages) {
                return;
            }

            // Check if payroll already exists for this date
            $month = Carbon::parse($attendance->date)->format('Y-m');
            $payroll = \App\Models\Hr\Payroll::where('employee_id', $employee->id)
                ->where('month', $month)
                ->where('payroll_type', 'daily')
                ->whereDate('created_at', $attendance->date)
                ->first();

            $payrollService = app(PayrollCalculationService::class);

            \DB::beginTransaction();

            if ($payroll) {
                // UPDATE Existing Payroll
                // 1. Snapshot old values for delta calculation
                $oldCarriedForwardToNext = $payroll->carried_forward_to_next ?? 0;

                // 2. Temporarily set employee pending deductions to what it was for THIS payroll
                // This ensures re-calculation uses the correct starting point
                $currentGlobalPending = $employee->pending_deductions;
                $employee->pending_deductions = $payroll->carried_forward_deduction ?? 0;

                // 3. Recalculate
                $payrollData = $payrollService->calculateDailyPayroll($employee, $attendance);

                // 4. Restore employee global pending (memory only, DB update comes later)
                $employee->pending_deductions = $currentGlobalPending;

                // 5. Update Payroll Record
                $payroll->update(Arr::except($payrollData, [
                    'allowance_details', 'deduction_details', 'new_pending_deductions',
                ]));

                // 6. Refresh Details (Delete old, add new)
                $payroll->details()->delete();
                $payrollService->savePayrollDetails(
                    $payroll,
                    $payrollData['allowance_details'] ?? [],
                    $payrollData['deduction_details'] ?? []
                );

                // 7. Update Employee Pending Deductions (Delta Logic)
                // We apply the DIFFERENCE between new and old result to the current global balance
                $newCarriedForwardToNext = $payrollData['new_pending_deductions'] ?? 0;
                $delta = $newCarriedForwardToNext - $oldCarriedForwardToNext;

                if ($delta != 0) {
                    // Fetch fresh instance to ensure atomicity/accuracy
                    $freshEmployee = Employee::find($employee->id);
                    $freshEmployee->update([
                        'pending_deductions' => $freshEmployee->pending_deductions + $delta,
                    ]);
                }

                \Log::info("Daily payroll updated for employee {$employee->full_name} (ID: {$employee->id}). Delta: {$delta}");

            } else {
                // CREATE New Payroll
                $payrollData = $payrollService->calculateDailyPayroll($employee, $attendance);

                $payroll = \App\Models\Hr\Payroll::create(array_merge(
                    ['employee_id' => $employee->id],
                    Arr::except($payrollData, ['allowance_details', 'deduction_details', 'new_pending_deductions'])
                ));

                $payrollService->savePayrollDetails(
                    $payroll,
                    $payrollData['allowance_details'] ?? [],
                    $payrollData['deduction_details'] ?? []
                );

                $payrollService->updatePendingDeductions(
                    $employee,
                    $payrollData['new_pending_deductions'] ?? 0
                );

                \Log::info("Daily payroll auto-generated for employee {$employee->full_name} (ID: {$employee->id})");
            }

            \DB::commit();

        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error('Auto-generate daily payroll failed: '.$e->getMessage());
        }
    }

    /**
     * Manually trigger mark absent command
     */
    public function markAbsent()
    {
        if (! auth()->user()->can('hr.attendance.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        try {
            \Illuminate\Support\Facades\Artisan::call('attendance:mark-absent');

            return response()->json([
                'success' => true,
                'message' => 'Absent marking process completed successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Mark attendance across a date range for one or all employees
     */
    public function markRange(Request $request)
    {
        if (! auth()->user()->can('hr.attendance.create')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'start_date'   => 'required|date',
            'end_date'     => 'required|date|after_or_equal:start_date',
            'employee_id'  => 'nullable',
            'status'       => 'required|in:present,absent,late,leave',
            'clock_in'     => 'nullable|date_format:H:i',
            'clock_out'    => 'nullable|date_format:H:i',
            'skip_off_days' => 'nullable|boolean',
            'skip_holidays' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $startDate = Carbon::parse($request->start_date);
            $endDate   = Carbon::parse($request->end_date);

            if ($startDate->diffInDays($endDate) > 62) {
                return response()->json(['error' => 'Date range cannot exceed 62 days at once.'], 422);
            }

            $empId = $request->employee_id;
            $branchId = auth()->user()?->getBranchId();

            if ($empId && $empId !== 'all') {
                $employees = Employee::with('shift')
                    ->where('id', $empId)
                    ->where('status', 'active')
                    ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                    ->get();
            } else {
                $employees = Employee::with('shift')
                    ->where('status', 'active')
                    ->when($branchId, fn ($q) => $q->branchScoped($branchId))
                    ->get();
            }

            if ($employees->isEmpty()) {
                return response()->json(['error' => 'No active employees found for the selection.'], 404);
            }

            $status       = $request->status;
            $clockIn      = $request->clock_in ?? null;
            $clockOut     = $request->clock_out ?? null;
            $skipOffDays  = $request->boolean('skip_off_days', true);
            $skipHolidays = $request->boolean('skip_holidays', true);

            $processedCount = 0;

            \Illuminate\Support\Facades\DB::beginTransaction();

            $current = $startDate->copy();
            while ($current->lte($endDate)) {
                $dateStr = $current->format('Y-m-d');

                foreach ($employees as $employee) {
                    if ($skipOffDays) {
                        $offDays = $employee->weekly_off ? array_map('trim', explode(',', strtolower($employee->weekly_off))) : ['sunday'];
                        if (in_array(strtolower($current->format('l')), $offDays)) {
                            continue;
                        }
                    }

                    if ($skipHolidays && Holiday::isHoliday($dateStr, $employee->id)) {
                        continue;
                    }

                    if ($status !== 'leave' && Leave::hasApprovedLeave($employee->id, $dateStr)) {
                        continue;
                    }

                    $updateData = [
                        'status'   => $status,
                        'clock_in' => $clockIn,
                        'clock_out'=> $clockOut,
                    ];

                    if ($clockIn) {
                        $updateData['check_in_time'] = Carbon::parse($dateStr . ' ' . $clockIn)->toDateTimeString();
                        $updateData['check_in_location'] = 'Range Mark (HR)';
                    } else {
                        $updateData['check_in_time'] = null;
                    }

                    if ($clockOut) {
                        $checkOutAt = Carbon::parse($dateStr . ' ' . $clockOut);
                        if ($clockIn && Carbon::parse($clockOut)->lessThan(Carbon::parse($clockIn))
                            && $this->attendanceCalculation->isOvernightShift($employee->getStartTime(), $employee->getEndTime())) {
                            $checkOutAt->addDay();
                        }
                        $updateData['check_out_time'] = $checkOutAt->toDateTimeString();
                        $updateData['check_out_location'] = 'Range Mark (HR)';
                    } else {
                        $updateData['check_out_time'] = null;
                    }

                    $isLate = false;
                    $lateMinutes = 0;
                    $isEarlyLeave = false;
                    $earlyLeaveMinutes = 0;
                    $totalHours = 0;

                    if ($clockIn && $status !== 'absent') {
                        $shiftStart   = $employee->getStartTime();
                        $graceMinutes = $employee->getGraceMinutes();
                        $shiftStartDt = Carbon::parse($dateStr . ' ' . Carbon::parse($shiftStart)->format('H:i:s'));
                        $checkInDt    = Carbon::parse($dateStr . ' ' . $clockIn);
                        $lateMinutes = $this->attendanceCalculation->calculateLateMinutes(
                            $checkInDt,
                            $shiftStartDt,
                            $graceMinutes,
                            $employee->getEndTime()
                        );

                        if ($lateMinutes > 0) {
                            $isLate = true;
                            $updateData['status'] = 'late';
                        }
                    }

                    if ($clockOut && $status !== 'absent') {
                        $shiftEnd   = $employee->getEndTime();
                        $shiftEndDt = Carbon::parse($dateStr . ' ' . Carbon::parse($shiftEnd)->format('H:i:s'));
                        $shiftStartDt = Carbon::parse($dateStr . ' ' . Carbon::parse($employee->getStartTime())->format('H:i:s'));
                        if ($shiftEndDt->lessThanOrEqualTo($shiftStartDt)) {
                            $shiftEndDt->addDay();
                        }
                        $checkOutDt = Carbon::parse($dateStr . ' ' . $clockOut);
                        if ($clockIn && Carbon::parse($clockOut)->lessThan(Carbon::parse($clockIn))
                            && $this->attendanceCalculation->isOvernightShift($employee->getStartTime(), $shiftEnd)) {
                            $checkOutDt->addDay();
                        }

                        if ($checkOutDt->lt($shiftEndDt)) {
                            $isEarlyLeave = true;
                            $earlyLeaveMinutes = $this->attendanceCalculation->calculateEarlyDepartureMinutes($checkOutDt, $shiftEndDt);
                        }
                    }

                    if ($clockIn && $clockOut && $status !== 'absent') {
                        $totalHours = $this->attendanceCalculation->calculateWorkingHours(
                            $clockIn,
                            $clockOut,
                            $employee->getStartTime(),
                            $employee->getEndTime()
                        );
                    }

                    if ($status === 'absent') {
                        $updateData['clock_in'] = null;
                        $updateData['clock_out'] = null;
                        $updateData['check_in_time'] = null;
                        $updateData['check_out_time'] = null;
                        $isLate = false;
                        $lateMinutes = 0;
                        $isEarlyLeave = false;
                        $earlyLeaveMinutes = 0;
                        $totalHours = 0;
                    }

                    $updateData['is_late'] = $isLate;
                    $updateData['late_minutes'] = $lateMinutes;
                    $updateData['is_early_leave'] = $isEarlyLeave;
                    $updateData['early_leave_minutes'] = $earlyLeaveMinutes;
                    $updateData['total_hours'] = $totalHours;

                    $attendanceRecord = Attendance::updateOrCreate(
                        ['employee_id' => $employee->id, 'date' => $dateStr],
                        $updateData
                    );

                    $processedCount++;

                    if (! empty($clockOut) && $attendanceRecord) {
                        $this->autoGenerateDailyPayroll($employee, $attendanceRecord);
                    }
                }

                $current->addDay();
            }

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                'success' => "Range Attendance updated successfully ({$processedCount} records processed).",
                'reload' => true,
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Get monthly attendance report for an employee
     */
    public function monthlyReport(Request $request)
    {
        if (! auth()->user()->can('hr.attendance.view')) {
            return response()->json(['error' => 'Unauthorized action.'], 403);
        }

        $employeeId = $request->get('employee_id');
        $month = $request->get('month', Carbon::today()->format('Y-m'));

        if (! $employeeId) {
            return response()->json(['error' => 'Please select an employee.'], 422);
        }

        $branchId = auth()->user()?->getBranchId();
        $employee = Employee::with(['department', 'designation', 'shift'])
            ->when($branchId, fn ($q) => $q->branchScoped($branchId))
            ->find($employeeId);
        if (! $employee) {
            return response()->json(['error' => 'Employee not found.'], 404);
        }

        $startDate = Carbon::parse($month . '-01')->startOfMonth();
        $endDate   = Carbon::parse($month . '-01')->endOfMonth();

        $attendances = Attendance::where('employee_id', $employee->id)
            ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->with('employee.shift')
            ->get()
            ->keyBy('date');

        $offDays = $employee->weekly_off ? array_map('trim', explode(',', strtolower($employee->weekly_off))) : ['sunday'];

        $days = [];
        $summary = [
            'total_days' => $startDate->daysInMonth,
            'present' => 0,
            'late' => 0,
            'absent' => 0,
            'leave' => 0,
            'off_day' => 0,
            'holiday' => 0,
            'total_hours' => 0,
            'total_late_minutes' => 0,
        ];

        $current = $startDate->copy();
        while ($current->lte($endDate)) {
            $dateStr = $current->format('Y-m-d');
            $dayName = strtolower($current->format('l'));
            $isWeeklyOff = in_array($dayName, $offDays);
            $isHoliday = Holiday::isHoliday($dateStr, $employee->id);
            $holidayInfo = $isHoliday ? Holiday::getHoliday($dateStr, $employee->id) : null;
            $approvedLeave = Leave::getApprovedLeave($employee->id, $dateStr);

            $att = $attendances->get($dateStr);

            $dayStatus = 'absent';
            $badgeClass = 'bg-danger';
            $clockIn = '-';
            $clockOut = '-';
            $hours = 0;
            $lateMins = 0;
            $remarks = '';

            if ($att) {
                $clockIn  = $att->clock_in ? Carbon::parse($att->clock_in)->format('h:i A') : ($att->check_in_time ? Carbon::parse($att->check_in_time)->format('h:i A') : '-');
                $clockOut = $att->clock_out ? Carbon::parse($att->clock_out)->format('h:i A') : ($att->check_out_time ? Carbon::parse($att->check_out_time)->format('h:i A') : '-');
                $hours    = $att->total_hours ?? 0;
                $lateMins = $att->late_minutes ?? 0;
                $remarks  = $att->check_in_location ?? '';
            }

            // HOLIDAY CHECK FIRST: If date is declared as a holiday for this employee, it takes full priority
            if ($isHoliday) {
                $dayStatus = 'holiday';
                $badgeClass = 'bg-secondary';
                $holidayName = $holidayInfo ? $holidayInfo->name : 'Holiday';
                if ($att && ($clockIn !== '-' || $clockOut !== '-')) {
                    $remarks = $holidayName . ' (Punched: ' . $clockIn . ' - ' . $clockOut . ')';
                } else {
                    $remarks = $holidayName;
                }
                $summary['holiday']++;
            } elseif ($approvedLeave) {
                $dayStatus = 'leave';
                $badgeClass = 'bg-info text-dark';
                $remarks = $approvedLeave->leave_type . ' Leave';
                $summary['leave']++;
            } elseif ($isWeeklyOff && (!$att || $att->status === 'absent')) {
                $dayStatus = 'off_day';
                $badgeClass = 'bg-dark';
                $remarks = 'Weekly Off';
                $summary['off_day']++;
            } elseif ($att) {
                if ($att->status == 'late' || ($att->status == 'present' && $att->is_late)) {
                    $dayStatus = 'late';
                    $badgeClass = 'bg-warning text-dark';
                    $summary['late']++;
                    $summary['present']++;
                } elseif ($att->status == 'present') {
                    $dayStatus = 'present';
                    $badgeClass = 'bg-success';
                    $summary['present']++;
                } elseif ($att->status == 'leave') {
                    $dayStatus = 'leave';
                    $badgeClass = 'bg-info text-dark';
                    $summary['leave']++;
                } else {
                    $dayStatus = 'absent';
                    $badgeClass = 'bg-danger';
                    $summary['absent']++;
                }
            } else {
                if ($isWeeklyOff) {
                    $dayStatus = 'off_day';
                    $badgeClass = 'bg-dark';
                    $remarks = 'Weekly Off';
                    $summary['off_day']++;
                } elseif ($current->isPast() && !$current->isToday()) {
                    $dayStatus = 'absent';
                    $badgeClass = 'bg-danger';
                    $summary['absent']++;
                } else {
                    $dayStatus = 'upcoming';
                    $badgeClass = 'bg-light text-muted border';
                }
            }

            $summary['total_hours'] += $hours;
            $summary['total_late_minutes'] += $lateMins;

            $days[] = [
                'date' => $current->format('d M, Y'),
                'day_name' => $current->format('l'),
                'status' => ucfirst($dayStatus),
                'badge_class' => $badgeClass,
                'clock_in' => $clockIn,
                'clock_out' => $clockOut,
                'hours' => number_format($hours, 2),
                'late_mins' => $lateMins,
                'remarks' => $remarks,
            ];

            $current->addDay();
        }

        $summary['total_hours'] = number_format($summary['total_hours'], 2);

        return response()->json([
            'success' => true,
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->full_name,
                'code' => $employee->employee_id_code ?? $employee->id,
                'department' => $employee->department->name ?? 'N/A',
                'designation' => $employee->designation->name ?? 'N/A',
                'shift' => $employee->shift->name ?? 'Standard Shift',
            ],
            'month_label' => $startDate->format('F Y'),
            'summary' => $summary,
            'days' => $days,
        ]);
    }
}
