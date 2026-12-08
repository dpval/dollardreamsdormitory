<?php
/*
 * Admin: update something. POST fields: type, id, csrf + the fields below.
 *   type=booking  move_in, move_out, price, payment, ref_admin, bed  (track_booking.php)
 *   type=setup    creates the tracker's tables, once             (tenants.php, expenses.php)
 *   type=stay     action = in | undo_in | out | undo_out         (tenants.php, tenant.php)
 *   type=confirm  how = sms | manual, message                      (track_booking.php)
 *   type=remarks  remarks                                        (tenant.php)
 *   type=expense  paid = 1 | 0                                   (expenses.php)
 *   type=test_email  sends a test to notify_emails               (notifications.php)
 *   type=viewing  status = Pending | Confirmed | Done | Cancelled  (viewing_sched.php)
 * Replies "success" or an error message.
 */
require_once "auth.php";
require_admin_api();
include "db.php";

$type = $_POST['type'] ?? '';
$id   = (int)($_POST['id'] ?? 0);

switch ($type) {
    case 'booking':
        update_booking($conn, $id);
        break;
    case 'viewing':
        update_viewing_status($conn, $id);
        break;
    case 'test_email':
        $error = send_notification_email('Test from Dollar Dreams', '<p>Notifications are working. New bookings and viewing requests will arrive like this one.</p>');
        echo $error === '' ? 'success' : $error;
        break;
    case 'setup':
        echo tracker_setup($conn) ?: 'success';
        break;
    case 'stay':
    case 'confirm':
    case 'remarks':
    case 'expense':
        if (!tracker_ready($conn)) {
            exit('Please set up the tracker first.');
        }
        ('update_' . $type)($conn, $id);
        break;
    default:
        http_response_code(400);
        exit('Unknown update type.');
}

/* ---------- helpers ---------- */

/* Save dates, rate and payment status of one booking. */
function update_booking($conn, $id) {
    $price   = max(0, (float)($_POST['price'] ?? 0));
    $payment = ($_POST['payment'] ?? '0') === '1' ? 1 : 0;
    $in      = parse_date($_POST['move_in'] ?? '');
    $out     = parse_date($_POST['move_out'] ?? '');

    if (!$in || !$out) {
        exit('Please enter valid move-in and move-out dates.');
    }
    if ($out < $in) {
        exit('Move-out must be on or after move-in.');
    }

    $row = get_booking($conn, $id);
    if (!$row) {
        exit('Booking not found.');
    }
    $tracker = tracker_ready($conn);
    $ref = null;
    if ($tracker && trim($_POST['ref_admin'] ?? '') !== '') {
        $ref = clean_ref($_POST['ref_admin']);
        if (!$ref) {
            exit('The reference number does not look right. Use letters and numbers only.');
        }
    }

    $moveIn  = $in->format('Y-m-d');
    $moveOut = $out->format('Y-m-d');
    // Same dates: keep the days already agreed. New dates: count them again.
    $days = ($moveIn === $row['calc']['move_in'] && $moveOut === $row['calc']['move_out']) ? $row['calc']['days'] : null;
    $price_it = fn($paid) => calculate_booking($moveIn, $moveOut, $price, $paid, $row['reservation_fee'], $row['paid_so_far'], $row['stay'], $days);
    $calc = $price_it($payment);

    /* With the tracker, Paid follows the list of payments. Choosing "Paid" records the rest as received today. */
    $addRest = 0;
    if ($tracker) {
        $left = round($calc['total'] - (float)$row['reservation_fee'] - (float)$row['paid_so_far'], 2);
        $was  = (int)$row['payment'];
        if ($was === 0 && $payment === 1) {
            $addRest = max(0, $left);
        } elseif ($was === 1 && $payment === 0) {
            if ($left <= 0) {
                exit('The recorded payments cover this stay. To undo one, open the guest in Tenants and remove the payment.');
            }
        } else {
            $payment = $left <= 0 ? 1 : 0;   // e.g. a paid stay that was extended now has a balance
        }
        $calc = $price_it($payment);
    }
    $rate = $calc['rate'];   // store the rate actually used
    // The status column is only a copy; every page works the status out. Keep to the values it has always had.
    $status = $calc['status'] === 'OUT' ? 'OVERSTAY' : $calc['status'];

    $stmt = $conn->prepare("
        UPDATE bookings
        SET price = ?, payment = ?, move_in = ?, move_out = ?,
            term = ?, total = ?, balance = ?, status = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->bind_param('dissiddsi', $rate, $payment, $moveIn, $moveOut,
        $calc['days'], $calc['total'], $calc['balance'], $status, $id);

    if ($stmt->execute()) {
        $bed = $_POST['bed'] ?? null;   // only sent for bunk rooms; '' = not set
        if (in_array($bed, ['', 'Upper', 'Lower'], true) && bookings_has_bed($conn)) {
            $conn->query("UPDATE bookings SET bed = " . ($bed === '' ? 'NULL' : "'$bed'") . " WHERE id = $id");
        }
        if ($tracker) {
            $upd = $conn->prepare("UPDATE bookings SET ref_admin = ? WHERE id = ?");
            $upd->bind_param('si', $ref, $id);
            $upd->execute();
            if ($addRest > 0 && !add_payment($conn, $id, $addRest, date('Y-m-d'), 'Marked paid', null)) {
                sync_booking_payment($conn, $id);
                exit('The booking was saved, but the payment was not recorded. Please try again.');
            }
        }
        echo 'success';
    } else {
        error_log('update booking: ' . $stmt->error);
        echo 'Could not save the booking.';
    }
}

/* Mark a viewing request Pending / Confirmed / Done / Cancelled. */
function update_viewing_status($conn, $id) {
    $status = $_POST['status'] ?? '';
    if (!in_array($status, ['Pending', 'Confirmed', 'Done', 'Cancelled'], true)) {
        exit('Invalid status.');
    }
    // An older database may only allow the first three; saving would blank the status
    if ($status === 'Confirmed') {
        $col = $conn->query("SHOW COLUMNS FROM viewing_requests LIKE 'status'")->fetch_assoc();
        if (stripos($col['Type'], 'enum') === 0 && stripos($col['Type'], "'Confirmed'") === false) {
            exit('The database needs one update first: run step 4 of setup.sql in phpMyAdmin.');
        }
    }

    $stmt = $conn->prepare("UPDATE viewing_requests SET status = ? WHERE id = ?");
    $stmt->bind_param('si', $status, $id);
    echo $stmt->execute() ? 'success' : 'Could not update the status.';
}

/* ---------- tenant tracker ---------- */

function update_stay($conn, $id) {
    // action => [state the guest must be in, what it changes]
    $actions = [
        'in'       => ['none', 'checked_in_at = NOW()'],
        'undo_in'  => ['in', 'checked_in_at = NULL'],
        'out'      => ['in', 'checked_out_at = NOW()'],
        'undo_out' => ['out', 'checked_out_at = NULL'],
    ];
    $action = $_POST['action'] ?? '';
    if (!is_string($action) || !isset($actions[$action])) {
        exit('Unknown action.');
    }
    [$needs, $set] = $actions[$action];

    $b = get_booking($conn, $id);
    if (!$b) {
        exit('Booking not found.');
    }
    if ($b['stay'] !== $needs) {
        exit('This guest was already updated. Please reload the page.');
    }
    echo $conn->query("UPDATE bookings SET $set, updated_at = NOW() WHERE id = $id") ? 'success' : 'Could not update the guest.';
}

function update_remarks($conn, $id) {
    $remarks = trim($_POST['remarks'] ?? '');
    if (mb_strlen($remarks) > 2000) {
        exit('The note is too long.');
    }
    $stmt = $conn->prepare("UPDATE bookings SET remarks = ? WHERE id = ?");
    $stmt->bind_param('si', $remarks, $id);
    echo $stmt->execute() ? 'success' : 'Could not save the note.';
}

/* Paying a repeating bill adds the next one, unless it is already there. */
function update_expense($conn, $id) {
    $x = $conn->query("SELECT * FROM expenses WHERE id = $id")->fetch_assoc();
    if (!$x) {
        exit('Expense not found.');
    }
    $paidOn = ($_POST['paid'] ?? '') === '1' ? date('Y-m-d') : null;
    $stmt = $conn->prepare("UPDATE expenses SET paid_on = ? WHERE id = ?");
    $stmt->bind_param('si', $paidOn, $id);
    if (!$stmt->execute()) {
        exit('Could not update the expense.');
    }
    if ($paidOn && $x['repeats'] !== 'none') {
        $next = next_expense_date($x['due_date'], $x['repeats']);
        $sel = $conn->prepare("SELECT id FROM expenses WHERE category = ? AND unit_name <=> ? AND due_date = ? AND repeats = ? AND notes <=> ?");
        $sel->bind_param('sssss', $x['category'], $x['unit_name'], $next, $x['repeats'], $x['notes']);
        $sel->execute();
        if ($sel->get_result()->num_rows === 0) {
            $ins = $conn->prepare("INSERT INTO expenses (category, unit_name, amount, due_date, repeats, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
            $ins->bind_param('ssdsss', $x['category'], $x['unit_name'], $x['amount'], $next, $x['repeats'], $x['notes']);
            if (!$ins->execute()) {
                exit('Marked as paid, but the next bill could not be added. Please add it yourself.');
            }
        }
    }
    echo 'success';
}

/* Text the guest that the reservation is confirmed. how=manual only notes that the admin sent it by phone. */
function update_confirm($conn, $id) {
    $b = get_booking($conn, $id);
    if (!$b) {
        exit('Booking not found.');
    }
    $ref = (string)$b['ref_admin'];
    $why = confirm_blocked($b, $ref !== '' && ref_used_by($conn, $ref, $id) !== '' ? 1 : 0);
    if ($why !== '') {
        exit($why . '.');
    }
    if (($_POST['how'] ?? '') === 'sms') {
        $message = trim($_POST['message'] ?? '');
        if ($message === '' || mb_strlen($message) > 450) {
            exit('The message must be 1 to 450 letters long.');
        }
        if (!sms_by_phone() && stripos($message, 'test') === 0) {
            exit('Please do not start the message with "Test". The SMS service ignores those texts.');
        }
        if (!sms_ready()) {
            exit('Sending from the website is not set up yet.');
        }
        $mobile = clean_mobile($b['mobile']);
        if (!$mobile) {
            exit('This guest has no valid mobile number.');
        }
        $error = send_sms($mobile, $message);
        if ($error !== '') {
            exit($error);
        }
    }
    echo $conn->query("UPDATE bookings SET confirm_sent_at = NOW() WHERE id = $id") ? 'success' : 'The text was sent, but could not be marked as sent.';
}
