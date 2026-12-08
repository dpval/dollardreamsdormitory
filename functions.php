<?php
/*
 * Shared helpers. Loaded by db.php - don't include it directly.
 *
 * Pricing, booking status and room availability are calculated ONLY here,
 * so the booking page, booking tracker and dashboard always agree.
 */

require_once __DIR__ . '/tracker_functions.php';

date_default_timezone_set('Asia/Manila');   // book.php loads this file without db.php

/* Default rates when a booking has no custom price (price = 0). */
const RATE_DAILY   = 350.00;   // per day,   1-6 days
const RATE_WEEKLY  = 2400.00;  // per week,  7-29 days (extra days charged at RATE_DAILY)
const RATE_MONTHLY = 6500.00;  // per month, 30+ days  (extra days pro-rated)

const MIN_RESERVATION_FEE = 500;

/* Viewing hours: the default slot in the admin, and the times a guest can ask for when no slot is open. */
const VIEWING_FROM = '08:00';
const VIEWING_TO   = '14:00';
const VIEWING_MAX_DAYS = 90;   // how far ahead slots can repeat and guests can ask

/* Escape text for HTML output. */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* Accepts 09XXXXXXXXX or +639XXXXXXXXX (spaces/dashes ignored). Returns cleaned number or null. */
function clean_mobile($mobile) {
    $m = preg_replace('/[\s\-()]/', '', (string)$mobile);
    return preg_match('/^(09\d{9}|\+639\d{9})$/', $m) ? $m : null;
}

/* Returns a DateTime for a valid Y-m-d string, otherwise null. */
function parse_date($value) {
    $d = DateTime::createFromFormat('!Y-m-d', (string)$value);
    return ($d && $d->format('Y-m-d') === $value) ? $d : null;
}

/* Hourly start times within viewing hours: ['08:00' => '8:00 AM', ... '13:00' => '1:00 PM'] */
function viewing_times() {
    $times = [];
    for ($t = strtotime(VIEWING_FROM); $t < strtotime(VIEWING_TO); $t += 3600) {
        $times[date('H:i', $t)] = date('g:i A', $t);
    }
    return $times;
}

/* Days charged: the move-out day is not charged (9 Dec to 23 Dec = 14 days). Same-day stays count as 1. */
function stay_days($in, $out) {
    return $out <= $in ? 1 : $in->diff($out)->days;
}

/*
 * [price, days] to charge for a saved booking. The move-out day used to be charged, and the saved term shows which
 * rule a booking was priced under. Of the old ones:
 *   paid, or agreed as exactly one month -> keeps the days it was agreed with, until its dates are changed
 *   agreed as exactly one week           -> is now 6 days, so its weekly rate no longer applies
 */
function booking_terms($b) {
    $in  = parse_date($b['move_in']);
    $out = parse_date($b['move_out']);
    if (!$in || !$out || $out <= $in) {
        return [$b['price'], null];
    }
    $days = stay_days($in, $out);
    if ((int)$b['term'] === $days) {
        return [$b['price'], $days];
    }
    if ((int)$b['payment'] === 1 || $days === 29) {
        return [$b['price'], $days + 1];
    }
    return [$days === 6 ? 0 : $b['price'], $days];
}

/*
 * The one pricing formula for the whole site.
 * $price = 0 means "use the default rate for this length of stay".
 * $paidSoFar = payments received besides the reservation fee.
 * $stay = 'none' | 'in' | 'out' from the tenant tracker, or null before it is set up (then only dates decide the status).
 * $days = the days to charge, only for bookings priced under the old rule (see booking_terms); normally left out.
 */
function calculate_booking($moveIn, $moveOut, $price, $payment, $reservationFee, $paidSoFar = 0, $stay = null, $days = null) {
    $in  = parse_date($moveIn)  ?: new DateTime('today');
    $out = parse_date($moveOut) ?: clone $in;

    $days = $days ?? stay_days($in, $out);

    if ($days >= 30) {
        $tier = 'monthly';
        $rate = $price > 0 ? (float)$price : RATE_MONTHLY;
        $total = floor($days / 30) * $rate + ($days % 30) * ($rate / 30);
        $termText = floor($days / 30) . ' mo ' . ($days % 30) . ' day(s)';
    } elseif ($days >= 7) {
        $tier = 'weekly';
        $rate = $price > 0 ? (float)$price : RATE_WEEKLY;
        $total = floor($days / 7) * $rate + ($days % 7) * RATE_DAILY;
        $termText = floor($days / 7) . ' wk ' . ($days % 7) . ' day(s)';
    } else {
        $tier = 'daily';
        $rate = $price > 0 ? (float)$price : RATE_DAILY;
        $total = $days * $rate;
        $termText = $days . ' day(s)';
    }

    $total = round($total, 2);
    $paid = (int)$payment === 1;

    // Status
    $today = new DateTime('today');
    if ($stay === 'out') {
        $status = 'OUT';
    } elseif ($stay === 'in') {
        $status = $today <= $out ? 'IN' : 'OVERSTAY';
    } elseif (!$paid) {
        $status = 'PENDING';
    } elseif ($stay === 'none') {
        $status = $today <= $out ? 'UPCOMING' : 'OUT';
    } elseif ($today < $in) {
        $status = 'UPCOMING';
    } elseif ($today <= $out) {
        $status = 'IN';
    } else {
        $status = 'OVERSTAY';
    }

    return [
        'move_in'   => $in->format('Y-m-d'),
        'move_out'  => $out->format('Y-m-d'),
        'days'      => $days,
        'tier'      => $tier,
        'rate'      => $rate,
        'term_text' => $termText,
        'total'     => $total,
        'balance'   => $paid ? 0.0 : max(0, round($total - (float)$reservationFee - (float)$paidSoFar, 2)),
        'status'    => $status,
    ];
}

/* Bedspace units have "bed" in the room type; capacity is the "-N" at the end of the description. */
function unit_capacity($roomType, $description) {
    if (stripos((string)$roomType, 'bed') === false) {
        return [false, 1];
    }
    $beds = preg_match('/-\s*(\d+)\s*$/', (string)$description, $m) ? max(1, (int)$m[1]) : 1;
    return [true, $beds];
}

/* Bunk beds: how many upper and lower beds a bedspace has (4 beds = 2 and 2, 3 = 1 and 2), or [] when there is no choice. */
function bed_levels($roomType, $description) {
    [$isBed, $beds] = unit_capacity($roomType, $description);
    return $isBed && $beds > 1 ? ['Upper' => intdiv($beds, 2), 'Lower' => $beds - intdiv($beds, 2)] : [];
}

/* True when bookings can store the bed. Adds the column the first time, so there is nothing to run by hand. */
function bookings_has_bed($conn) {
    static $has = null;
    if ($has === null) {
        try {
            $r = $conn->query("SHOW COLUMNS FROM bookings LIKE 'bed'");
            $has = ($r && $r->num_rows > 0) || (bool)$conn->query("ALTER TABLE bookings ADD COLUMN bed VARCHAR(10) NULL");
        } catch (mysqli_sql_exception $ex) {
            error_log('bed column: ' . $ex->getMessage());
            $has = false;
        }
    }
    return $has;
}

/* "Bedspace Room, upper bed" */
function room_label($b) {
    return $b['room_type'] . (!empty($b['bed']) ? ', ' . strtolower($b['bed']) . ' bed' : '');
}

/*
 * Availability of every unit TODAY. Only bookings that haven't ended yet count:
 *   paid booking            -> takes a bed/room
 *   unpaid with reservation -> holds a bed/room (reserved)
 * With the tenant tracker: a checked-in guest takes the bed until check-out, paid or not, and check-out frees it.
 * Returns [unit_id => row + is_bedspace, capacity, booked, reserved, available, status, beds].
 * beds = ['Upper' => beds open, 'Lower' => beds open], or [] for rooms without a choice. Guests whose bed
 * is not set only lower the total, so set it in Bookings to keep upper and lower right.
 */
function get_unit_availability($conn) {
    $today = date('Y-m-d');
    $taken = [];

    $isIn  = tracker_ready($conn) ? 'checked_in_at IS NOT NULL' : 'FALSE';
    $isOut = tracker_ready($conn) ? 'checked_out_at IS NOT NULL' : 'FALSE';
    $level = fn($name) => bookings_has_bed($conn) ? "SUM(bed = '$name' AND (payment = 1 OR reservation_fee > 0 OR $isIn))" : '0';
    $stmt = $conn->prepare("
        SELECT unit_id,
               {$level('Upper')} AS upper_taken,
               {$level('Lower')} AS lower_taken,
               SUM(payment = 1 OR $isIn) AS paid,
               SUM(payment = 0 AND reservation_fee > 0 AND NOT ($isIn)) AS reserved
        FROM bookings
        WHERE (move_out >= ? OR $isIn) AND NOT ($isOut)
        GROUP BY unit_id
    ");
    $stmt->bind_param('s', $today);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $taken[(int)$r['unit_id']] = [(int)$r['paid'], (int)$r['reserved'], ['Upper' => (int)$r['upper_taken'], 'Lower' => (int)$r['lower_taken']]];
    }
    $stmt->close();

    $units = [];
    $result = $conn->query("SELECT * FROM units ORDER BY id ASC");
    while ($u = $result->fetch_assoc()) {
        [$isBed, $capacity] = unit_capacity($u['room_type'], $u['description']);
        [$paid, $reserved, $bedsTaken] = $taken[(int)$u['id']] ?? [0, 0, ['Upper' => 0, 'Lower' => 0]];

        $booked    = min($capacity, $paid);
        $reserved  = min($capacity - $booked, $reserved);
        $available = $capacity - $booked - $reserved;

        $u['is_bedspace'] = $isBed;
        $u['capacity']    = $capacity;
        $u['booked']      = $booked;
        $u['reserved']    = $reserved;
        $u['available']   = $available;
        $u['status']      = $available > 0 ? 'available' : ($booked >= $capacity ? 'booked' : 'reserved');
        $u['beds']        = [];
        if (bookings_has_bed($conn)) {
            foreach (bed_levels($u['room_type'], $u['description']) as $name => $n) {
                $u['beds'][$name] = min($available, max(0, $n - $bedsTaken[$name]));
            }
        }
        $units[(int)$u['id']] = $u;
    }
    return $units;
}

/*
 * Checks an uploaded file by its real contents. Returns the file extension
 * to save it with, or an error message string prefixed with "!".
 */
function check_upload($field, $label, array $allowed, $maxMb) {
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) {
        return "!Please upload your $label.";
    }
    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        return "!$label could not be uploaded (it may be too large). Please try a smaller file.";
    }
    if ($_FILES[$field]['size'] > $maxMb * 1024 * 1024) {
        return "!$label must be under {$maxMb}MB.";
    }

    $tmp = $_FILES[$field]['tmp_name'];
    $mime = null;
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    } else {
        $img = @getimagesize($tmp);
        if ($img) {
            $mime = $img['mime'];
        } elseif (file_get_contents($tmp, false, null, 0, 5) === '%PDF-') {
            $mime = 'application/pdf';
        }
    }

    $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    if (!isset($types[$mime]) || !in_array($types[$mime], $allowed, true)) {
        return "!$label must be a " . strtoupper(implode(', ', $allowed)) . ' file.';
    }
    return $types[$mime];
}

/* Moves a checked upload to $dir under a random name. Returns the saved path or null. */
function save_upload($field, $ext, $dir, $prefix = '') {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $path = $dir . date('Ymd_His') . '_' . $prefix . bin2hex(random_bytes(8)) . '.' . $ext;
    return move_uploaded_file($_FILES[$field]['tmp_name'], __DIR__ . '/' . $path) ? $path : null;
}

/* Deletes a unit photo from uploads/ unless another unit still uses it. */
function delete_unit_image_if_unused($conn, $path) {
    if (!$path || strpos($path, 'uploads/') !== 0 || strpos($path, '..') !== false) {
        return;
    }
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM units WHERE image = ?");
    $stmt->bind_param('s', $path);
    $stmt->execute();
    $inUse = (int)$stmt->get_result()->fetch_assoc()['n'];
    $stmt->close();

    $file = __DIR__ . '/' . $path;
    if ($inUse === 0 && is_file($file)) {
        unlink($file);
    }
}

/* True once setup.sql has added the payment_proof column. */
function bookings_has_payment_proof($conn) {
    static $has = null;
    if ($has === null) {
        $r = $conn->query("SHOW COLUMNS FROM bookings LIKE 'payment_proof'");
        $has = $r && $r->num_rows > 0;
    }
    return $has;
}

/* Emails the owners (notify_emails in config.php). Returns '' or what went wrong, which is also logged. Never stops the caller. */
function send_notification_email($subject, $html, $attachments = []) {
    global $config;
    if (empty($config['notify_emails'])) {
        $error = 'No email addresses in config.php (notify_emails).';
    } elseif (!empty($config['smtp_user']) && !empty($config['smtp_pass'])) {
        $error = send_by_smtp($subject, $html, $attachments);
    } elseif ((!empty($config['resend_api_key']) || !empty($config['resend_keys'])) && function_exists('curl_init')) {
        $error = send_by_resend($subject, $html, $attachments);
    } else {
        $error = 'Email is not set up in config.php.';
    }
    if ($error !== '') {
        error_log('Notification email: ' . $error);
    }
    return $error;
}

/* Through a mailbox of your own: Gmail with an app password, unless smtp_host says otherwise. */
function send_by_smtp($subject, $html, $attachments) {
    global $config;
    foreach (['Exception', 'PHPMailer', 'SMTP'] as $file) {
        require_once __DIR__ . "/lib/phpmailer/$file.php";
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $config['smtp_host'] ?? 'smtp.gmail.com';
        $mail->Port       = (int)($config['smtp_port'] ?? 587);
        $mail->SMTPSecure = [587 => 'tls', 465 => 'ssl'][$mail->Port] ?? '';
        $mail->SMTPAuth   = true;
        $mail->Username   = $config['smtp_user'];
        $mail->Password   = str_replace(' ', '', $config['smtp_pass']);   // Google shows app passwords with spaces
        $mail->Timeout    = 15;
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom($config['smtp_user'], 'Dollar Dreams Dormitory');
        foreach ($config['notify_emails'] as $to) {
            $mail->addAddress($to);
        }
        foreach ($attachments as $a) {
            $mail->addStringAttachment(base64_decode($a['content']), $a['filename']);
        }
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
        $mail->send();
        return '';
    } catch (PHPMailer\PHPMailer\Exception $ex) {
        return $mail->ErrorInfo ?: $ex->getMessage();
    }
}

/*
 * Through resend.com. One email per address, so an address Resend refuses doesn't stop the others.
 * resend_keys can give an address its own key: without a verified domain, a key only reaches its account's owner.
 */
function send_by_resend($subject, $html, $attachments) {
    global $config;
    $errors = [];
    foreach ($config['notify_emails'] as $to) {
        $key = $config['resend_keys'][$to] ?? $config['resend_api_key'] ?? '';
        if ($key === '') {
            $errors[] = $to . ': no Resend key in config.php.';
            continue;
        }
        $payload = ['from' => $config['mail_from'], 'to' => [$to], 'subject' => $subject, 'html' => $html];
        if ($attachments) {
            $payload['attachments'] = $attachments;
        }
        $ch = curl_init($config['resend_url'] ?? 'https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
            ],
        ]);
        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code < 200 || $code >= 300) {
            $errors[] = $to . ': ' . (json_decode((string)$response, true)['message'] ?? (curl_error($ch) ?: "error $code"));
        }
        curl_close($ch);
    }
    return implode("\n", $errors);
}

/* Admin sidebar counts: unpaid bookings that haven't ended, and viewing requests still pending. */
function admin_counts($conn) {
    $today = date('Y-m-d');
    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM bookings WHERE payment = 0 AND move_out >= ?");
    $stmt->bind_param('s', $today);
    $stmt->execute();
    $bookings = (int)$stmt->get_result()->fetch_assoc()['n'];
    $stmt->close();
    $r = $conn->query("SELECT COUNT(*) AS n FROM viewing_requests WHERE status = 'Pending' OR status IS NULL");
    return ['bookings' => $bookings, 'viewings' => $r ? (int)$r->fetch_assoc()['n'] : 0];
}

/* "Juan Dela Cruz" -> "Juan D." for tight labels */
function short_name($name) {
    $parts = preg_split('/\s+/', trim((string)$name));
    if (count($parts) < 2) return $parts[0] ?? '';
    return $parts[0] . ' ' . mb_substr(end($parts), 0, 1) . '.';
}

/* "16A07" -> "16th floor" ; anything else -> "" */
function unit_floor_label($code) {
    if (!preg_match('/^(\d+)\s*[A-Z]/i', (string)$code, $m)) return '';
    $n = (int)$m[1];
    $v = $n % 100;
    $suffix = ($v >= 11 && $v <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    return $n . $suffix . ' floor';
}
