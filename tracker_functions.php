<?php
/*
 * Tenant tracker helpers. Loaded by functions.php - don't include it directly.
 *
 * A tenant IS a booking: checked_in_at / checked_out_at on the booking say where the guest is.
 * Money received is a list (tenant_payments). The payment schedule and the balance are always
 * worked out from that list plus the reservation fee, so changing dates or the rate never loses a payment.
 */

const PAYMENT_GRACE_DAYS = 3;   // a payment is "Late" this many days after its due date
const PAYMENT_METHODS    = ['GCash', 'Cash', 'Bank transfer', 'Other'];
const EXPENSE_CATEGORIES = ['Rent', 'Association fee', 'Water', 'Electric', 'Wifi', 'Gas', 'Maintenance', 'Insurance', 'Other'];
const EXPENSE_REPEATS    = ['none' => 'One time', 'monthly' => 'Every month', 'quarterly' => 'Every 3 months', 'yearly' => 'Every year'];

/* ---------- setup ---------- */

function has_payments_table($conn) {
    $r = $conn->query("SHOW TABLES LIKE 'tenant_payments'");
    return $r && $r->num_rows > 0;
}

/* True once the "Set up the tracker" button has been used (confirm_sent_at is its newest column). */
function tracker_ready($conn) {
    static $ready = false;
    if (!$ready && has_payments_table($conn)) {
        $r = $conn->query("SHOW COLUMNS FROM bookings LIKE 'confirm_sent_at'");
        $ready = $r && $r->num_rows > 0;
    }
    return $ready;
}

/* Adds the tracker's columns and tables. Only adds; safe to run twice. Returns '' or an error message. */
function tracker_setup($conn) {
    $run = function ($sql) use ($conn) {
        if ($conn->query($sql)) return true;
        error_log('tracker setup: ' . $conn->error);
        return false;
    };
    if (tracker_ready($conn)) {
        return '';
    }
    $firstTime = !has_payments_table($conn);

    $columns = [
        'ref_guest'      => 'VARCHAR(40) NULL',   // reference no. the guest typed
        'ref_admin'      => 'VARCHAR(40) NULL',   // reference no. the admin read in GCash
        'checked_in_at'  => 'DATETIME NULL',
        'checked_out_at' => 'DATETIME NULL',
        'remarks'        => 'TEXT NULL',
        'confirm_sent_at' => 'DATETIME NULL',     // when the confirmation text was sent to the guest
    ];
    foreach ($columns as $name => $type) {
        $r = $conn->query("SHOW COLUMNS FROM bookings LIKE '$name'");
        if ($r && $r->num_rows === 0 && !$run("ALTER TABLE bookings ADD COLUMN $name $type")) {
            return 'Could not add to the bookings table. Nothing was lost; please try again.';
        }
    }

    // Viewing requests can be "Confirmed" (setup.sql step 4)
    $r = $conn->query("SHOW COLUMNS FROM viewing_requests LIKE 'status'");
    $col = $r ? $r->fetch_assoc() : null;
    if ($col && stripos($col['Type'], 'enum') === 0 && stripos($col['Type'], "'Confirmed'") === false) {
        $run("ALTER TABLE viewing_requests MODIFY status VARCHAR(20) DEFAULT 'Pending'");
    }

    if (!$run("CREATE TABLE IF NOT EXISTS expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category VARCHAR(40) NOT NULL,
            unit_name VARCHAR(100) NULL,
            amount DECIMAL(10,2) NOT NULL,
            due_date DATE NOT NULL,
            repeats VARCHAR(12) NOT NULL DEFAULT 'none',
            notes VARCHAR(255) NULL,
            paid_on DATE NULL,
            created_at DATETIME NOT NULL
        ) DEFAULT CHARSET=utf8mb4")) {
        return 'Could not create the expenses table. Please try again.';
    }

    if (!$firstTime) {
        return '';
    }

    // Guests already here. Paid and inside their dates = checked in; paid and past move-out = moved out.
    $today = date('Y-m-d');
    $run("UPDATE bookings SET checked_in_at = move_in
          WHERE payment = 1 AND checked_in_at IS NULL AND move_in <= '$today'");
    $run("UPDATE bookings SET checked_out_at = move_out
          WHERE payment = 1 AND checked_in_at IS NOT NULL AND checked_out_at IS NULL AND move_out < '$today'");

    if (!$run("CREATE TABLE IF NOT EXISTS tenant_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            booking_id INT NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            paid_on DATE NOT NULL,
            method VARCHAR(40) NOT NULL,
            ref_no VARCHAR(40) NULL,
            created_at DATETIME NOT NULL,
            KEY booking_id (booking_id)
        ) DEFAULT CHARSET=utf8mb4")) {
        return 'Could not create the payments table. Please try again.';
    }

    // Bookings already marked Paid get their payment in the list, so old sales are not missing
    foreach ($conn->query("SELECT * FROM bookings WHERE payment = 1")->fetch_all(MYSQLI_ASSOC) as $b) {
        [$price, $days] = booking_terms($b);
        $calc = calculate_booking($b['move_in'], $b['move_out'], $price, 1, $b['reservation_fee'], 0, null, $days);
        $rest = round($calc['total'] - (float)$b['reservation_fee'], 2);
        if ($rest > 0) {
            $paidOn = parse_date(substr((string)$b['created_at'], 0, 10));
            add_payment($conn, (int)$b['id'], $rest, $paidOn ? $paidOn->format('Y-m-d') : $today, 'Before the tracker', null);
        }
    }
    return '';
}

/* ---------- bookings with their money ---------- */

/* Bookings plus unit_image, bed, paid_so_far (payments received, without the reservation fee), stay and calc. */
function get_bookings($conn, $orderBy = 'b.id DESC', $id = null) {
    $ready = tracker_ready($conn);
    $sum   = $ready ? '(SELECT COALESCE(SUM(p.amount), 0) FROM tenant_payments p WHERE p.booking_id = b.id)' : '0';
    $where = $id === null ? '' : 'WHERE b.id = ' . (int)$id;
    bookings_has_bed($conn);
    $rows  = $conn->query("SELECT b.*, u.image AS unit_image, $sum AS paid_so_far FROM bookings b LEFT JOIN units u ON u.id = b.unit_id
                           $where ORDER BY $orderBy")->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $i => $b) {
        $rows[$i]['bed'] = $b['bed'] ?? null;
        $stay = $ready ? stay_state($b) : null;
        $rows[$i]['stay'] = $stay;
        [$price, $days] = booking_terms($b);
        $rows[$i]['calc'] = calculate_booking($b['move_in'], $b['move_out'], $price, $b['payment'],
                                              $b['reservation_fee'], $b['paid_so_far'], $stay, $days);
    }
    return $rows;
}

function get_booking($conn, $id) {
    return get_bookings($conn, 'b.id', $id)[0] ?? null;
}

/* 'none' (not here yet) | 'in' | 'out' */
function stay_state($b) {
    if (!empty($b['checked_out_at'])) return 'out';
    return !empty($b['checked_in_at']) ? 'in' : 'none';
}

function add_payment($conn, $bookingId, $amount, $paidOn, $method, $ref) {
    $stmt = $conn->prepare("INSERT INTO tenant_payments (booking_id, amount, paid_on, method, ref_no, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
    $stmt->bind_param('idsss', $bookingId, $amount, $paidOn, $method, $ref);
    if (!$stmt->execute()) {
        error_log('add payment: ' . $stmt->error);
        return false;
    }
    return true;
}

/* After a payment is added or removed: a booking is Paid when nothing is left to pay. */
function sync_booking_payment($conn, $id) {
    $b = get_booking($conn, $id);
    if (!$b) return;
    $left = $b['calc']['total'] - (float)$b['reservation_fee'] - (float)$b['paid_so_far'];
    $paid = $left < 0.01 ? 1 : 0;
    $balance = $paid ? 0.0 : $left;
    // The rate and days are saved too, so the price stays the one that was paid
    $stmt = $conn->prepare("UPDATE bookings SET payment = ?, price = ?, term = ?, total = ?, balance = ?, updated_at = NOW() WHERE id = ?");
    $stmt->bind_param('ididdi', $paid, $b['calc']['rate'], $b['calc']['days'], $b['calc']['total'], $balance, $id);
    $stmt->execute();
}

/*
 * What is due and when: one payment per month (30 days), per week, or one for a short stay, plus the days left over.
 * Adds up to the booking total. Money received fills the oldest payment first.
 * Returns rows of [due, label, amount, left, state = paid | late | due | upcoming].
 */
function payment_schedule($b) {
    $calc  = $b['calc'];
    $daily = $calc['tier'] === 'daily';
    $block = $daily ? $calc['days'] : ($calc['tier'] === 'weekly' ? 7 : 30);
    $name  = $calc['tier'] === 'weekly' ? 'Week' : 'Month';
    $full  = intdiv($calc['days'], $block);
    $extra = $calc['days'] % $block;

    $items = [];   // [days after move-in, label, amount]
    for ($i = 0; $i < $full; $i++) {
        $items[] = [$i * $block, $daily ? 'Whole stay' : $name . ' ' . ($i + 1), $daily ? $calc['total'] : round($calc['rate'], 2)];
    }
    if ($extra) {
        $rest = round($calc['total'] - array_sum(array_column($items, 2)), 2);
        $items[] = [$full * $block, $extra === 1 ? 'Last day' : "Last $extra days", $rest];
    }

    $credit = (int)$b['payment'] === 1 ? $calc['total'] : (float)$b['reservation_fee'] + (float)$b['paid_so_far'];
    $today  = date('Y-m-d');
    $lateBy = date('Y-m-d', strtotime('-' . PAYMENT_GRACE_DAYS . ' days'));
    $rows = [];
    foreach ($items as [$offset, $label, $amount]) {
        $due    = date('Y-m-d', strtotime($calc['move_in'] . " +$offset days"));
        $used   = min($credit, $amount);
        $credit = round($credit - $used, 2);
        $left   = round($amount - $used, 2);
        $state  = $left <= 0 ? 'paid' : ($due <= $lateBy ? 'late' : ($due <= $today ? 'due' : 'upcoming'));
        $rows[] = ['due' => $due, 'label' => $label, 'amount' => $amount, 'left' => $left, 'state' => $state];
    }
    return $rows;
}

/* ---------- GCash / InstaPay reference numbers ---------- */

/* "8048 149 371521" -> "8048149371521"; null when it isn't a reference number. */
function clean_ref($value) {
    $ref = strtoupper(preg_replace('/[\s\-]/', '', (string)$value));
    return preg_match('/^[A-Z0-9]{6,30}$/', $ref) ? $ref : null;
}

/* Name of another guest whose booking or payment already uses this reference number, or ''. */
function ref_used_by($conn, $ref, $exceptBooking) {
    $stmt = $conn->prepare("
        SELECT name FROM bookings WHERE id <> ? AND (ref_admin = ? OR ref_guest = ?)
        UNION ALL
        SELECT b.name FROM tenant_payments p JOIN bookings b ON b.id = p.booking_id WHERE b.id <> ? AND p.ref_no = ?
        LIMIT 1");
    $stmt->bind_param('issis', $exceptBooking, $ref, $ref, $exceptBooking, $ref);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc()['name'] ?? '';
}

/* [pill class, text] for a booking's two reference numbers. $others = how many other bookings or payments use the same one. */
function ref_result($guest, $admin, $others = 0) {
    $guest = (string)$guest;
    $admin = (string)$admin;
    if ($admin === '') return $guest === '' ? ['', ''] : ['warn', 'Not checked yet'];
    if ($others > 0) return ['neg', 'Already used'];
    if ($guest === '') return ['', 'Guest gave none'];
    return $guest === $admin ? ['pos', 'Matches'] : ['neg', 'Does not match'];
}

/* ---------- the confirmation text to the guest ---------- */

/* Why the confirmation can't be sent yet, or '' when it can: the reference number must be checked first. */
function confirm_blocked($b, $refOthers) {
    if ((string)$b['ref_admin'] === '') return 'Type and save the reference no. first';
    return ref_result($b['ref_guest'], $b['ref_admin'], $refOthers)[0] === 'neg' ? 'The reference no. is not right yet' : '';
}

/* Plain letters only, so it stays one or two texts. No unit number and no rate: those are for the admin. */
function confirm_message($b) {
    $first = preg_split('/\s+/', trim($b['name']))[0];
    return "Hi $first, your Dollar Dreams reservation is confirmed. " . room_label($b) . ', '
        . date('j M', strtotime($b['calc']['move_in'])) . ' to ' . date('j M Y', strtotime($b['calc']['move_out']))
        . '. Reservation fee received: PHP ' . number_format((float)$b['reservation_fee'])
        . '. Address: 1655 Taft Ave, Malate, Manila. Questions? 0967 122 2193';
}

function sms_ready() {
    global $config;
    return (sms_by_phone() || !empty($config['sms_api_key'])) && function_exists('curl_init');
}

/* True when texts go out from the dorm's own SIM, through the "SMS Gateway for Android" app (sms-gate.app). */
function sms_by_phone() {
    global $config;
    return !empty($config['sms_phone_user']) && !empty($config['sms_phone_pass']);
}

/* One call to the phone app's server. Returns [http code, decoded reply]. */
function phone_api($method, $path, $body = null) {
    global $config;
    $ch = curl_init(($config['sms_phone_url'] ?? 'https://api.sms-gate.app/3rdparty/v1') . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_USERPWD        => $config['sms_phone_user'] . ':' . $config['sms_phone_pass'],
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 10,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $reply = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string)$reply, true)];
}

/* Sends one text from the dorm's phone and waits a few seconds for the phone to pick it up. Returns '' or an error message. */
function send_sms_by_phone($mobile, $message) {
    global $config;
    $body = [
        'textMessage'  => ['text' => $message],
        'phoneNumbers' => [preg_replace('/^0/', '+63', $mobile)],
        'ttl'          => 600,   // seconds; a phone that comes back later does not send an old text
    ];
    if (!empty($config['sms_phone_sim'])) {
        $body['simNumber'] = (int)$config['sms_phone_sim'];
    }
    [$code, $data] = phone_api('POST', '/messages', $body);
    if ($code < 200 || $code >= 300 || empty($data['id'])) {
        error_log("Phone SMS error $code: " . substr(json_encode($data), 0, 500));
        return $code === 401 ? 'The text was not sent. The phone app username or password in config.php is not right.'
                             : 'The text was not sent. The phone app did not accept it. Please try again.';
    }

    $path  = '/messages/' . rawurlencode($data['id']);
    $state = $data['state'] ?? 'Pending';
    for ($i = 0; $i < 8 && in_array($state, ['Pending', 'Processed'], true); $i++) {
        sleep(2);
        [$code, $now] = phone_api('GET', $path);
        if ($code === 200) $state = $now['state'] ?? $state;
    }
    if ($state === 'Failed') {
        return 'The text was not sent. Check the load and signal of the phone with the SMS app.';
    }
    if ($state === 'Pending') {   // the phone never picked it up: take it back, so trying again can't send it twice
        [$code] = phone_api('DELETE', $path);
        if ($code !== 409) {      // 409 = the phone just took it after all
            return 'The text was not sent. The phone with the SMS app seems to be off or offline.';
        }
    }
    return '';
}

/* Sends one text: from the dorm's phone if that is set up, otherwise through Semaphore (semaphore.co). Returns '' or an error message. */
function send_sms($mobile, $message) {
    global $config;
    if (sms_by_phone()) {
        return send_sms_by_phone($mobile, $message);
    }
    $fields = ['apikey' => $config['sms_api_key'], 'number' => ltrim($mobile, '+'), 'message' => $message];
    if (!empty($config['sms_sender'])) {
        $fields['sendername'] = $config['sms_sender'];
    }
    $ch = curl_init($config['sms_url'] ?? 'https://api.semaphore.co/api/v4/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_TIMEOUT        => 20,
    ]);
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Accepted = a list with one message that has an id; anything else is an error
    $data = json_decode((string)$response, true);
    if ($code >= 200 && $code < 300 && !empty($data[0]['message_id']) && strcasecmp($data[0]['status'] ?? '', 'Failed') !== 0) {
        return '';
    }
    error_log("SMS error $code: " . substr((string)$response, 0, 500));
    return 'The text was not sent. Check your Semaphore credits and API key, or send it from your phone.';
}

/* ---------- small things ---------- */

function peso($n) {
    $n = (float)$n;
    return '₱' . number_format($n, abs($n - round($n)) < 0.005 ? 0 : 2);
}

function receipt_no($paymentId) {
    return 'DD-' . str_pad((string)$paymentId, 6, '0', STR_PAD_LEFT);
}

/* Same day next month / quarter / year; the 31st becomes the last day of a shorter month. */
function next_expense_date($date, $repeats) {
    $months = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12][$repeats] ?? 0;
    $d = new DateTime($date);
    $day = (int)$d->format('j');
    $d->modify('first day of this month')->modify("+$months months");
    $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($day, (int)$d->format('t')));
    return $d->format('Y-m-d');
}
