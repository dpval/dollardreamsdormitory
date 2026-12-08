<?php
/*
 * Save something new. POST field "type" picks what:
 *   type=booking   Public  - guest books a room (book.php)               -> "success" or error
 *   type=viewing   Public  - guest requests a viewing (book.php, index.php)  -> "success" or error
 *                  sends schedule (an open slot), or request_date + request_time when no slot is open
 *   type=tenant    Admin   - add a walk-in tenant, already checked in (tenants.php)   -> "success" or error
 *   type=payment   Admin   - record money received from a tenant (tenant.php)         -> "success" or error
 *   type=expense   Admin   - add a bill (expenses.php)                                -> "success" or error
 *   type=schedule  Admin   - add a viewing time slot (viewing_sched.php) -> back to viewing_sched.php
 */
include "db.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('invalid_method');
}

switch ($_POST['type'] ?? '') {
    case 'booking':
        save_booking($conn);
        break;
    case 'viewing':
        save_viewing($conn);
        break;
    case 'tenant':
    case 'payment':
    case 'expense':
        require_once "auth.php";
        require_admin_api();
        if (!tracker_ready($conn)) {
            exit('Please set up the tracker first.');
        }
        ('save_' . $_POST['type'])($conn);
        break;
    case 'schedule':
        require_once "auth.php";
        require_admin_api();
        save_schedule($conn);
        break;
    default:
        http_response_code(400);
        exit('Unknown save type.');
}

/* =====================================================================
   BOOKING (public)
   ===================================================================== */
function save_booking($conn) {
    /* ---------- Guest details ---------- */
    $unitId = (int)($_POST['unit_id'] ?? 0);
    $name   = trim($_POST['name'] ?? '');
    $mobile = clean_mobile($_POST['mobile'] ?? '');
    $email  = trim($_POST['email'] ?? '');
    $fee    = (float)($_POST['reservation_fee'] ?? 0);
    $ref    = clean_ref($_POST['ref_no'] ?? '');
    $in     = parse_date($_POST['move_in'] ?? '');
    $out    = parse_date($_POST['move_out'] ?? '');

    if ($name === '' || mb_strlen($name) > 100) {
        exit('Please enter your full name.');
    }
    if (!$mobile) {
        exit('Please enter a valid mobile number (e.g. 09171234567).');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        exit('Please enter a valid email address, or leave it blank.');
    }
    if ($fee < MIN_RESERVATION_FEE) {
        exit('The reservation fee must be at least ₱' . MIN_RESERVATION_FEE . '.');
    }
    if (!$ref) {
        exit('Please enter the reference number on your GCash or InstaPay receipt.');
    }
    if (tracker_ready($conn) && ref_used_by($conn, $ref, 0) !== '') {
        exit('This reference number was already used for a reservation. If you already sent yours, we have it. If not, please call 0967 122 2193.');
    }
    if (!$in || !$out) {
        exit('Please choose your move-in and move-out dates.');
    }
    if ($in < new DateTime('today')) {
        exit('The move-in date cannot be in the past.');
    }
    if ($out < $in) {
        exit('The move-out date must be on or after the move-in date.');
    }

    /* ---------- Room: details come from the database, not the browser ---------- */
    $units = get_unit_availability($conn);
    if (!isset($units[$unitId])) {
        exit('That room no longer exists. Please reload the page.');
    }
    $unit = $units[$unitId];
    if ($unit['available'] < 1) {
        exit('Sorry, this room was just taken. Please reload the page and choose another.');
    }
    $bed = $_POST['bed'] ?? '';
    if (!$unit['beds']) {
        $bed = null;
    } elseif (!is_string($bed) || !isset($unit['beds'][$bed])) {
        exit('Please choose the upper or lower bed.');
    } elseif ($unit['beds'][$bed] < 1) {
        exit('Sorry, the ' . strtolower($bed) . ' bed was just taken. Please reload the page and choose another.');
    }

    /* ---------- Files: checked first, so a rejected booking leaves nothing behind ---------- */
    $idExt  = check_upload('id_upload', 'Government ID', ['jpg', 'png', 'webp', 'pdf'], 5);
    $payExt = check_upload('payment_proof', 'GCash receipt', ['jpg', 'png', 'webp'], 5);
    foreach ([$idExt, $payExt] as $check) {
        if ($check[0] === '!') {
            exit(substr($check, 1));
        }
    }

    // Private folder: blocked from browsers by private_uploads/.htaccess
    $idPath  = save_upload('id_upload', $idExt, 'private_uploads/', 'id_');
    $payPath = save_upload('payment_proof', $payExt, 'private_uploads/', 'pay_');
    if (!$idPath || !$payPath) {
        exit('Could not save your files. Please try again.');
    }

    /* ---------- Save ---------- */
    $moveIn  = $in->format('Y-m-d');
    $moveOut = $out->format('Y-m-d');
    $price   = 0;   // 0 = default rate for the length of stay; the admin can change it in the tracker
    $payment = 0;
    $calc    = calculate_booking($moveIn, $moveOut, $price, $payment, $fee);

    $cols = "unit_id, unit_name, room_type, description, name, mobile, email, id_upload,
             move_in, move_out, term, reservation_fee, price, payment, total, balance, status";
    $marks = "?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?";
    $types = "isssssssssiddidds";
    $params = [
        $unitId, $unit['unit_name'], $unit['room_type'], $unit['description'],
        $name, $mobile, $email, $idPath,
        $moveIn, $moveOut, $calc['days'], $fee, $price, $payment,
        $calc['total'], $calc['balance'], $calc['status'],
    ];
    if (bookings_has_payment_proof($conn)) {
        $cols  .= ", payment_proof";
        $marks .= ",?";
        $types .= "s";
        $params[] = $payPath;
    }
    if (tracker_ready($conn)) {
        $cols  .= ", ref_guest";
        $marks .= ",?";
        $types .= "s";
        $params[] = $ref;
    }
    if ($bed) {
        $cols  .= ", bed";
        $marks .= ",?";
        $types .= "s";
        $params[] = $bed;
    }

    $stmt = $conn->prepare("INSERT INTO bookings ($cols, created_at) VALUES ($marks, NOW())");
    $stmt->bind_param($types, ...$params);

    if (!$stmt->execute()) {
        error_log('save booking: ' . $stmt->error);
        @unlink(__DIR__ . '/' . $idPath);
        @unlink(__DIR__ . '/' . $payPath);
        exit('Sorry, your booking could not be saved. Please try again.');
    }

    /* ---------- Email the owner (the booking is saved even if this fails) ---------- */
    $attachments = [];
    foreach (['Government-ID' => $idPath, 'Payment-Proof' => $payPath] as $label => $path) {
        $attachments[] = [
            'filename' => $label . '.' . pathinfo($path, PATHINFO_EXTENSION),
            'content'  => base64_encode(file_get_contents(__DIR__ . '/' . $path)),
        ];
    }

    $photo = __DIR__ . '/' . $unit['image'];
    if ($unit['image'] && is_file($photo)) {
        $attachments[] = ['filename' => 'Room-Photo.' . pathinfo($photo, PATHINFO_EXTENSION), 'content' => base64_encode(file_get_contents($photo))];
    }

    send_notification_email('New Booking & Reservation Request Received', "
        <h2>New Room Reservation Details</h2>
        <p><strong>Full Name:</strong> " . e($name) . "</p>
        <p><strong>Mobile:</strong> " . e($mobile) . "</p>
        <p><strong>Email:</strong> " . e($email) . "</p>
        <p><strong>Unit Name:</strong> " . e($unit['unit_name']) . "</p>
        <p><strong>Room Type:</strong> " . e($unit['room_type']) . "</p>
        <p><strong>Bed:</strong> " . ($bed ? "$bed bed" : 'Whole room') . "</p>
        <p><strong>Description:</strong> " . e($unit['description']) . "</p>
        <p><strong>Reservation Fee:</strong> &#8369;" . number_format($fee, 2) . "</p>
        <p><strong>Reference No. (typed by the guest):</strong> " . e($ref) . "</p>
        <p><strong>Move-In Date:</strong> " . e($moveIn) . "</p>
        <p><strong>Move-Out Date:</strong> " . e($moveOut) . "</p>
        <p><strong>Total Term:</strong> " . e($calc['term_text']) . "</p>
        <p><strong>Estimated Total:</strong> &#8369;" . number_format($calc['total'], 2) . "</p>
        <p><em>Government ID, payment proof and the room photo are attached.</em></p>
    ", $attachments);

    echo 'success';
}

/* =====================================================================
   VIEWING REQUEST (public)
   ===================================================================== */
function save_viewing($conn) {
    $name     = trim($_POST['name'] ?? '');
    $mobile   = clean_mobile($_POST['mobile'] ?? '');
    $schedule = trim($_POST['schedule'] ?? '');

    // No open slot: the guest asked for their own date. The admin confirms it on viewing_sched.php.
    if ($schedule === '' && isset($_POST['request_date'])) {
        $date  = parse_date($_POST['request_date']);
        $times = viewing_times();
        $time  = (string)($_POST['request_time'] ?? '');
        if (!$date || $date <= new DateTime('today') || $date > new DateTime('today +' . VIEWING_MAX_DAYS . ' days')) {
            exit('Please choose a date from tomorrow up to ' . VIEWING_MAX_DAYS . ' days ahead.');
        }
        if (!isset($times[$time])) {
            exit('Please choose a viewing time.');
        }
        $schedule = $date->format('l, F d, Y') . ' / ' . $times[$time] . ' (requested)';
    }

    if ($name === '' || $schedule === '') {
        exit('Please fill in all fields.');
    }
    if (!$mobile) {
        exit('Please enter a valid mobile number (e.g. 09171234567).');
    }
    if (mb_strlen($name) > 100 || mb_strlen($schedule) > 150) {
        exit('Input is too long.');
    }

    $stmt = $conn->prepare("
        INSERT INTO viewing_requests (name, mobile, schedule, status, created_at)
        VALUES (?, ?, ?, 'Pending', NOW())
    ");
    $stmt->bind_param('sss', $name, $mobile, $schedule);

    if (!$stmt->execute()) {
        error_log('save viewing: ' . $stmt->error);
        exit('Sorry, your request could not be saved. Please try again.');
    }

    send_notification_email('New Customer Viewing Request Received', "
        <h2>New Viewing Request</h2>
        <p><strong>Customer Name:</strong> " . e($name) . "</p>
        <p><strong>Mobile Number:</strong> " . e($mobile) . "</p>
        <p><strong>Requested Schedule Slot:</strong> " . e($schedule) . "</p>
        <p><strong>Status:</strong> Pending</p>
    ");

    echo 'success';
}

/* =====================================================================
   VIEWING TIME SLOT (admin form on viewing_sched.php)
   ===================================================================== */
function save_schedule($conn) {
    $back = function ($key, $message) {
        header('Location: viewing_sched.php?' . $key . '=' . urlencode($message));
        exit();
    };

    $date   = parse_date($_POST['date'] ?? '');
    $start  = $_POST['time_start'] ?? '';
    $end    = $_POST['time_end'] ?? '';
    $repeat = $_POST['repeat'] ?? 'once';
    $steps  = ['once' => null, 'daily' => '+1 day', 'weekly' => '+1 week'];

    if (!$date || !preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        $back('error', 'Please fill in the date and both times.');
    }
    if ($date < new DateTime('today')) {
        $back('error', 'The date cannot be in the past.');
    }
    if ($end <= $start) {
        $back('error', 'The end time must be after the start time.');
    }
    if (!array_key_exists($repeat, $steps)) {
        $back('error', 'Please choose how the slot repeats.');
    }

    /* ---------- The dates: one, or every day / week up to and including "until" ---------- */
    $dates = [clone $date];
    if ($steps[$repeat]) {
        $until = parse_date($_POST['until'] ?? '');
        if (!$until || $until <= $date) {
            $back('error', 'Choose a "repeat until" date after the first date.');
        }
        if ($until > (clone $date)->modify('+' . VIEWING_MAX_DAYS . ' days')) {
            $back('error', 'Slots can repeat for up to ' . VIEWING_MAX_DAYS . ' days at a time.');
        }
        for ($d = (clone $date)->modify($steps[$repeat]); $d <= $until; $d->modify($steps[$repeat])) {
            $dates[] = clone $d;
        }
    }

    /* ---------- Save, leaving out days that already have a slot at that time ---------- */
    $clash  = $conn->prepare("SELECT id FROM viewing_schedule WHERE date = ? AND time_start < ? AND time_end > ? LIMIT 1");
    $insert = $conn->prepare("INSERT INTO viewing_schedule (day, date, time_start, time_end) VALUES (?, ?, ?, ?)");
    $added = $skipped = 0;
    foreach ($dates as $d) {
        $day     = $d->format('l');   // e.g. "Monday", taken from the date
        $dateStr = $d->format('Y-m-d');

        $clash->bind_param('sss', $dateStr, $end, $start);
        $clash->execute();
        if ($clash->get_result()->num_rows > 0) {
            $skipped++;
            continue;
        }
        $insert->bind_param('ssss', $day, $dateStr, $start, $end);
        if (!$insert->execute()) {
            error_log('save schedule: ' . $insert->error);
            $back('error', $added ? "Only $added of " . count($dates) . ' slots were saved. Please try again.' : 'Could not save the slot.');
        }
        $added++;
    }

    if ($added === 0) {
        $back('error', 'There is already an open slot at that time.');
    }
    $back('ok', ($added === 1 ? '1 slot added.' : "$added slots added.")
        . ($skipped ? " $skipped skipped, already open at that time." : ''));
}

/* =====================================================================
   TENANT TRACKER (admin)
   ===================================================================== */

/* A walk-in: a booking made by the admin, with no files or reservation fee, checked in at once. */
function save_tenant($conn) {
    $name   = trim($_POST['name'] ?? '');
    $mobile = clean_mobile($_POST['mobile'] ?? '');
    $unitId = (int)($_POST['unit_id'] ?? 0);
    $price  = max(0, (float)($_POST['price'] ?? 0));
    $in     = parse_date($_POST['move_in'] ?? '');
    $out    = parse_date($_POST['move_out'] ?? '');

    if ($name === '' || mb_strlen($name) > 100) {
        exit('Please enter the full name.');
    }
    if (!$mobile) {
        exit('Please enter a valid mobile number (e.g. 09171234567).');
    }
    if (!$in || !$out || $out < $in) {
        exit('Please choose a move-in date, and a move-out date on or after it.');
    }
    if ($in > new DateTime('today')) {
        exit('A walk-in moves in today or earlier. For a later date, use the booking page.');
    }
    $unit = get_unit_availability($conn)[$unitId] ?? null;
    if (!$unit) {
        exit('Please choose a unit.');
    }
    if ($unit['available'] < 1) {
        exit('That unit is full.');
    }
    $bed = $_POST['bed'] ?? '';
    if (!$unit['beds']) {
        $bed = null;
    } elseif (!is_string($bed) || !isset($unit['beds'][$bed])) {
        exit('Please choose the upper or lower bed.');
    } elseif ($unit['beds'][$bed] < 1) {
        exit('The ' . strtolower($bed) . ' bed in that unit is taken.');
    }

    $moveIn  = $in->format('Y-m-d');
    $moveOut = $out->format('Y-m-d');
    $calc = calculate_booking($moveIn, $moveOut, $price, 0, 0, 0, 'in');
    $stmt = $conn->prepare("
        INSERT INTO bookings (unit_id, unit_name, room_type, description, name, mobile, email, id_upload, move_in, move_out,
                              term, reservation_fee, price, payment, total, balance, status, checked_in_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, '', '', ?, ?, ?, 0, ?, 0, ?, ?, 'PENDING', NOW(), NOW())
    ");
    $stmt->bind_param('isssssssiddd', $unitId, $unit['unit_name'], $unit['room_type'], $unit['description'], $name, $mobile,
        $moveIn, $moveOut, $calc['days'], $calc['rate'], $calc['total'], $calc['balance']);
    if (!$stmt->execute()) {
        error_log('save tenant: ' . $stmt->error);
        exit('Could not add the tenant. Please try again.');
    }
    if ($bed) {
        $conn->query("UPDATE bookings SET bed = '$bed' WHERE id = " . (int)$stmt->insert_id);   // Upper or Lower, checked above
    }
    echo 'success';
}

function save_payment($conn) {
    $id     = (int)($_POST['id'] ?? 0);
    $amount = round((float)($_POST['amount'] ?? 0), 2);
    $paidOn = parse_date($_POST['paid_on'] ?? '');
    $method = $_POST['method'] ?? '';
    $typed  = trim($_POST['ref_no'] ?? '');
    $ref    = $typed === '' ? null : clean_ref($typed);

    $b = get_booking($conn, $id);
    if (!$b) {
        exit('Tenant not found.');
    }
    $balance = $b['calc']['balance'];
    if ($balance <= 0) {
        exit('This stay is already fully paid.');
    }
    if ($amount <= 0) {
        exit('Please enter the amount received.');
    }
    if ($amount > $balance + 0.005) {
        exit('That is more than the balance of ' . peso($balance) . '. If the guest is staying longer, change the move-out date in Bookings first.');
    }
    if (!$paidOn || $paidOn > new DateTime('today')) {
        exit('Please enter the date it was paid (today or earlier).');
    }
    if (!in_array($method, PAYMENT_METHODS, true)) {
        exit('Please choose how it was paid.');
    }
    if ($typed !== '' && !$ref) {
        exit('The reference number does not look right. Use letters and numbers only.');
    }
    if ($method === 'GCash' && !$ref) {
        exit('Please enter the GCash reference number.');
    }
    if ($ref) {
        $other = ref_used_by($conn, $ref, $id);
        if ($other !== '') {
            exit("Reference number $ref is already used for $other.");
        }
        $dup = $conn->prepare("SELECT id FROM tenant_payments WHERE booking_id = ? AND ref_no = ?");
        $dup->bind_param('is', $id, $ref);
        $dup->execute();
        if ($dup->get_result()->num_rows > 0 || in_array($ref, [$b['ref_guest'], $b['ref_admin']], true)) {
            exit("Reference number $ref is already recorded for this tenant.");
        }
    }

    if (!add_payment($conn, $id, $amount, $paidOn->format('Y-m-d'), $method, $ref)) {
        exit('Could not save the payment. Please try again.');
    }
    sync_booking_payment($conn, $id);
    echo 'success';
}

function save_expense($conn) {
    $category = $_POST['category'] ?? '';
    $unit     = trim($_POST['unit_name'] ?? '') ?: null;
    $amount   = round((float)($_POST['amount'] ?? 0), 2);
    $due      = parse_date($_POST['due_date'] ?? '');
    $repeats  = $_POST['repeats'] ?? '';
    $notes    = trim($_POST['notes'] ?? '') ?: null;

    if (!in_array($category, EXPENSE_CATEGORIES, true)) {
        exit('Please choose a category.');
    }
    if ($amount <= 0) {
        exit('Please enter the amount.');
    }
    if (!$due) {
        exit('Please enter the due date.');
    }
    if (!is_string($repeats) || !isset(EXPENSE_REPEATS[$repeats])) {
        exit('Please choose how often it repeats.');
    }
    if (mb_strlen((string)$notes) > 255 || mb_strlen((string)$unit) > 100) {
        exit('The note is too long.');
    }

    $dueStr = $due->format('Y-m-d');
    $stmt = $conn->prepare("INSERT INTO expenses (category, unit_name, amount, due_date, repeats, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param('ssdsss', $category, $unit, $amount, $dueStr, $repeats, $notes);
    if (!$stmt->execute()) {
        error_log('save expense: ' . $stmt->error);
        exit('Could not save the expense. Please try again.');
    }
    echo 'success';
}
