<?php
require_once __DIR__ . '/includes.php';
require_login();
if (is_clinic_staff()) { header('Location: index.php'); exit; }

$pdo = db();
ensure_runtime_schema($pdo);
$page = $_GET['page'] ?? 'home';
if (!in_array($page, ['home', 'inventory', 'request_appointment'], true)) $page = 'home';
$error = $_SESSION['portal_error'] ?? '';
$message = $_SESSION['portal_message'] ?? '';
unset($_SESSION['portal_error'], $_SESSION['portal_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['action'] ?? '') === 'cancel_request') {
            $pdo->beginTransaction();
            $lookup = $pdo->prepare('SELECT id,status,patient_id FROM appointments WHERE id=? AND user_id=? FOR UPDATE');
            $lookup->execute([(int)($_POST['appointment_id'] ?? 0), (int)$_SESSION['user']['id']]);
            $appointment = $lookup->fetch();
            if (!$appointment || $appointment['status'] !== 'Scheduled') throw new RuntimeException('Only pending appointment requests can be cancelled.');
            $patientId = $appointment['patient_id'] === null ? null : (int)$appointment['patient_id'];
            $pdo->prepare('DELETE FROM appointments WHERE id=?')->execute([$appointment['id']]);
            remove_unused_online_patient($pdo, $patientId);
            $pdo->commit();
            $_SESSION['portal_message'] = 'Your appointment request was cancelled.';
        } elseif (($_POST['action'] ?? '') === 'delete_request') {
            $delete = $pdo->prepare('DELETE FROM appointments WHERE id=? AND user_id=?');
            $delete->execute([(int)($_POST['appointment_id'] ?? 0), (int)$_SESSION['user']['id']]);
            if (!$delete->rowCount()) throw new RuntimeException('Appointment request was not found.');
            $_SESSION['portal_message'] = 'Your appointment request was deleted.';
        } else {
            $date = $_POST['appointment_date'] ?? '';
            $time = $_POST['appointment_time'] ?? '';
            $reason = trim($_POST['reason'] ?? '');
            $firstName = trim($_POST['requester_first_name'] ?? '');
            $middleName = trim($_POST['requester_middle_name'] ?? '');
            $lastName = trim($_POST['requester_last_name'] ?? '');
            $suffix = trim($_POST['requester_suffix'] ?? '');
            $gender = $_POST['requester_gender'] ?? '';
            $age = filter_var($_POST['requester_age'] ?? '', FILTER_VALIDATE_INT);
            $phone = trim($_POST['requester_phone'] ?? '');
            $address = trim($_POST['requester_address'] ?? '');
            $birthDate = trim($_POST['requester_birth_date'] ?? '');
            $emergencyContact = trim($_POST['requester_emergency_contact'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d')) throw new RuntimeException('Choose a valid date today or later.');
            if (!preg_match('/^\d{2}:\d{2}$/', $time) || $reason === '') throw new RuntimeException('Enter the appointment time and reason.');
            if ($birthDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate) || !checkdate((int)substr($birthDate, 5, 2), (int)substr($birthDate, 8, 2), (int)substr($birthDate, 0, 4)) || $birthDate > date('Y-m-d'))) throw new RuntimeException('Enter a valid birth date that is not in the future.');
            if ($firstName === '' || $lastName === '' || !in_array($gender, ['Female','Male','Other'], true) || $age === false || $age < 0 || $age > 130 || $phone === '' || $address === '') throw new RuntimeException('Complete all required personal information.');
            $requesterName = trim(implode(' ', array_filter([$firstName,$middleName,$lastName,$suffix], fn($part) => $part !== '')));
            $insert = $pdo->prepare("INSERT INTO appointments(user_id,requester_name,requester_first_name,requester_middle_name,requester_last_name,requester_suffix,requester_gender,requester_age,requester_phone,requester_address,requester_birth_date,requester_emergency_contact,physician,appointment_date,appointment_time,reason,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?, 'To be assigned',?,?,?,'Scheduled')");
            $insert->execute([$_SESSION['user']['id'],$requesterName,$firstName,$middleName ?: null,$lastName,$suffix ?: null,$gender,$age,$phone,$address,$birthDate ?: null,$emergencyContact ?: null,$date,$time,$reason]);
            $_SESSION['portal_message'] = 'Your appointment request was submitted. Please wait for clinic confirmation.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['portal_error'] = $e instanceof PDOException ? 'The request could not be saved. Please try again.' : $e->getMessage();
    }
    header('Location: portal.php#request-appointment');
    exit;
}

$medicines = $pdo->query('SELECT item_name,category,quantity,unit,expiry_date,public_description FROM inventory WHERE is_medicine=1 AND public_visible=1 AND quantity>0 AND (expiry_date IS NULL OR expiry_date>=CURDATE()) ORDER BY category,item_name')->fetchAll();
$stmt = $pdo->prepare('SELECT id,appointment_date,appointment_time,confirmed_date,confirmed_time,reason,status,physician,notes FROM appointments WHERE user_id=? ORDER BY appointment_date DESC,appointment_time DESC');
$stmt->execute([$_SESSION['user']['id']]);
$appointments = $stmt->fetchAll();
$appointmentStatusLabels = ['Scheduled' => 'Pending', 'Confirmed' => 'Confirmed', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled', 'No-show' => 'No-show'];
$title = $page === 'inventory' ? 'Inventory' : 'Request Appointment';
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>CarePoint Clinic · Patient Portal</title>
    <link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png">
    <link rel="stylesheet" href="assets/style.css?v=portal-refresh-1">
</head>
<body class="portal-site">
<header class="portal-nav">
    <a class="portal-brand" href="#home" aria-label="CarePoint Clinic home">
        <img src="assets/barangay-clinic-logo.png" alt="">
        <span><b>CarePoint</b><small>Barangay Clinic</small></span>
    </a>
    <button class="portal-menu-toggle" type="button" aria-expanded="false" aria-controls="portal-nav-links">Menu</button>
    <nav class="portal-nav-links" id="portal-nav-links" aria-label="Main navigation">
        <a href="#home" class="active" data-section="home">Home</a>
        <a href="#inventory" data-section="inventory">Inventory</a>
        <a href="#request-appointment" data-section="request-appointment">Request Appointment</a>
    </nav>
    <div class="portal-account"><span class="portal-user-avatar"><?=h(strtoupper(substr($_SESSION['user']['name'],0,1)))?></span><span class="portal-user-name"><?=h($_SESSION['user']['name'])?></span><a class="portal-signout" href="logout.php?scope=user">Sign out</a></div>
</header>
<main class="portal-main">
    <?php if($error || $message): ?><div class="portal-flash-wrap">
        <?php if($error): ?><div class="alert error" role="alert"><?=h($error)?></div><?php endif; ?>
        <?php if($message): ?><div class="alert success" role="status"><?=h($message)?></div><?php endif; ?>
    </div><?php endif; ?>

    <section class="portal-section portal-home" id="home" data-portal-section>
        <div class="portal-hero">
            <div class="portal-hero-copy">
                <p class="portal-kicker"><span></span> COMMUNITY HEALTH, CLOSER TO HOME</p>
                <h1>Care for your health.<br><em>Care for one another.</em></h1>
                <p class="portal-hero-intro">Welcome back, <?=h($_SESSION['user']['name'])?>. Use the patient portal to learn about clinic services, check available medicines, and request a visit.</p>
                <div class="portal-hero-actions"><a class="portal-button portal-button-light" href="#request-appointment">Request an appointment <span>→</span></a><a class="portal-text-link" href="#inventory">Browse medicines</a></div>
                <div class="portal-hero-note"><span class="portal-note-icon">+</span><span><b>Here for your community</b><small>Connect with your barangay clinic through one convenient portal.</small></span></div>
            </div>
            <div class="portal-hero-art" role="img" aria-label="Illustration of a community clinic">
                <div class="portal-art-badge portal-art-badge-top"><span>✚</span> Community care</div>
                <div class="portal-art-badge portal-art-badge-bottom"><span>✓</span> Your health matters</div>
                <div class="portal-art-caption"><small>CAREPOINT CLINIC</small><b>Healthy communities<br>start with care.</b></div>
            </div>
        </div>

        <div class="portal-section-heading"><p class="portal-kicker">WELCOME TO CAREPOINT</p><h2>Your local partner in better health</h2><p>We help make essential clinic information and services easier to access for residents and families.</p></div>
        <div class="portal-purpose-grid">
            <article class="portal-purpose-card"><span class="portal-card-icon">◎</span><p class="portal-kicker">OUR MISSION</p><h3>Care that reaches everyone</h3><p>To support the community with respectful, accessible primary care and clear information that helps people make informed health decisions.</p></article>
            <article class="portal-purpose-card"><span class="portal-card-icon">⌖</span><p class="portal-kicker">OUR VISION</p><h3>A healthier, stronger community</h3><p>To build a community where every person can take practical steps toward wellness and connect with local health services when needed.</p></article>
        </div>

        <div class="portal-section-heading portal-section-heading-left"><p class="portal-kicker">HOW WE CAN HELP</p><h2>Clinic services</h2><p>Choose a service below to continue in the portal.</p></div>
        <div class="portal-service-grid">
            <a class="portal-service-card" href="#request-appointment"><span class="portal-service-icon">▦</span><span class="portal-service-number">01 / VISITS</span><h3>Appointment requests</h3><p>Send a visit request and check its status or clinic confirmation in My Appointment Requests.</p><span class="portal-card-arrow">Request a visit <b>→</b></span></a>
            <a class="portal-service-card" href="#inventory"><span class="portal-service-icon">＋</span><span class="portal-service-number">02 / MEDICINES</span><h3>Medicine availability</h3><p>Review the medicines currently listed as available by the clinic, including quantity and expiry details.</p><span class="portal-card-arrow">View inventory <b>→</b></span></a>
            <article class="portal-service-card"><span class="portal-service-icon">♡</span><span class="portal-service-number">03 / WELLNESS</span><h3>Health information</h3><p>Explore simple, general wellness and prevention tips for you and your household.</p><span class="portal-card-arrow">Read health tips <b>↓</b></span></article>
        </div>

        <section class="portal-prenatal-card" aria-labelledby="prenatal-heading">
            <div class="portal-prenatal-intro"><span class="portal-prenatal-icon">♡</span><p class="portal-kicker">MATERNAL HEALTH</p><h2 id="prenatal-heading">Prenatal care, supported at every visit</h2><p>Prenatal care connects expectant mothers with health professionals for checkups, guidance, and follow-up throughout pregnancy. Contact the clinic to ask about available maternal health services or use the appointment form to request a visit.</p><a class="portal-prenatal-link" href="#request-appointment">Request a clinic visit <b>→</b></a></div>
            <div class="portal-prenatal-details">
                <article><span>01</span><div><h3>Keep maternal records organized</h3><p>Clinic records may include patient and contact details, relevant medical history, prenatal consultation notes, assessments, and treatment or follow-up information.</p></div></article>
                <article><span>02</span><div><h3>Include preventive care</h3><p>Immunization history and other relevant maternal health information can help the healthcare team understand care provided over time.</p></div></article>
                <article><span>03</span><div><h3>Protect personal information</h3><p>Maternal health details are private. Share them directly with authorized clinic staff so they can be handled with appropriate confidentiality.</p></div></article>
                <div class="portal-prenatal-guidance"><b>Plan care with a health professional</b><p>WHO recommends early antenatal care and eight contacts during pregnancy. A qualified provider can advise on the appropriate timing and care for each person.</p><a href="https://www.who.int/activities/promoting-healthy-pregnancy" target="_blank" rel="noopener noreferrer">WHO: Promoting healthy pregnancy ↗</a></div>
            </div>
        </section>

        <div class="portal-health-grid">
            <article class="portal-health-card"><div class="portal-health-title"><span class="portal-health-icon">✳</span><div><p class="portal-kicker">EVERYDAY WELLNESS</p><h3>Small habits, healthier days</h3></div></div><ul><li>Wash your hands regularly with soap and clean water.</li><li>Choose varied, nourishing foods and drink safe water.</li><li>Make time for regular movement and enough rest.</li><li>Take medicines only as directed by a health professional.</li></ul></article>
            <article class="portal-health-card portal-health-card-accent"><div class="portal-health-title"><span class="portal-health-icon">⌂</span><div><p class="portal-kicker">PREVENTION</p><h3>Protect your household</h3></div></div><ul><li>Ask the clinic about recommended vaccinations and checkups.</li><li>Keep your surroundings clean and remove standing water.</li><li>Use safe food handling and keep drinking water covered.</li><li>Seek advice from a health professional when you feel unwell.</li></ul></article>
        </div>
        <p class="portal-health-disclaimer">Health information on this page is general education and does not replace advice or diagnosis from a qualified health professional.</p>
    </section>

    <section class="portal-section" id="inventory" data-portal-section>
        <div class="portal-page-heading"><div><p class="portal-kicker">CLINIC MEDICINES</p><h2>Available inventory</h2><p>Browse items currently in stock and marked visible by the clinic.</p></div><span class="portal-heading-mark">＋</span></div>
        <?php if($medicines): ?><div class="portal-medicine-grid">
            <?php foreach($medicines as $m): ?><article class="portal-medicine-card"><div class="portal-medicine-card-top"><span class="portal-medicine-icon">＋</span><span class="portal-stock-badge"><i></i> In stock</span></div><p class="portal-medicine-category"><?=h($m['category'])?></p><h3><?=h($m['item_name'])?></h3><p class="portal-medicine-description"><?=h($m['public_description'] ?: 'Please contact the clinic for more information about this item.')?></p><div class="portal-medicine-meta"><span><small>Available</small><b><?=h($m['quantity'])?> <?=h($m['unit'])?></b></span><span><small>Expiry</small><b><?=h($m['expiry_date']?date('M j, Y',strtotime($m['expiry_date'])):'Not listed')?></b></span></div></article><?php endforeach; ?>
        </div><?php else: ?><div class="portal-empty"><span>＋</span><h3>No medicines available right now</h3><p>The clinic has no in-stock medicines listed at this time. Please check again later.</p></div><?php endif; ?>
    </section>

    <section class="portal-section" id="request-appointment" data-portal-section>
        <div class="portal-page-heading"><div><p class="portal-kicker">PLAN YOUR VISIT</p><h2>Request an appointment</h2><p>Complete the form below. Your request stays pending until the clinic reviews it.</p></div><span class="portal-heading-mark">▦</span></div>
        <div class="portal-appointment-layout">
            <section class="portal-form-card"><div class="portal-card-heading"><span class="portal-card-icon">▦</span><div><h3>Appointment details</h3><p>Fields marked as required must be completed.</p></div></div>
                <form method="post" class="portal-appointment-form"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><div class="form-grid"><label>First name<input name="requester_first_name" maxlength="80" required></label><label>Middle name <small>Optional</small><input name="requester_middle_name" maxlength="80"></label><label>Last name<input name="requester_last_name" maxlength="80" required></label><label>Suffix <small>Optional</small><input name="requester_suffix" maxlength="20" placeholder="Jr., Sr., III"></label><label>Gender<select name="requester_gender" required><option value="">Select gender</option><option>Female</option><option>Male</option><option>Other</option></select></label><label>Age<input type="number" name="requester_age" min="0" max="130" required></label><label>Contact number<input type="tel" name="requester_phone" maxlength="40" required></label><label>Emergency contact <small>Optional</small><input type="text" name="requester_emergency_contact" maxlength="160"></label><label>Birth date <small>Optional</small><input type="date" name="requester_birth_date" max="<?=h(date('Y-m-d'))?>"></label><label class="span-two">Home address<input name="requester_address" maxlength="255" required></label><label>Preferred date<input type="date" name="appointment_date" min="<?=h(date('Y-m-d'))?>" required></label><label>Preferred time<input type="time" name="appointment_time" required></label><label class="span-two">Reason for visit<input name="reason" maxlength="255" required></label></div><div class="portal-form-actions"><p>Your appointment is not confirmed until the clinic updates its status.</p><button class="portal-button portal-button-primary" type="submit">Submit request <span>→</span></button></div></form>
            </section>
            <aside class="portal-appointment-aside"><span class="portal-aside-icon">♡</span><p class="portal-kicker">WHAT HAPPENS NEXT</p><h3>We’ll keep you updated</h3><ol><li><span>1</span><div><b>Send your request</b><small>Provide your contact details and preferred schedule.</small></div></li><li><span>2</span><div><b>Clinic review</b><small>The clinic team will review your requested appointment.</small></div></li><li><span>3</span><div><b>Check your requests</b><small>See updates and notes in the section below.</small></div></li></ol></aside>
        </div>
        <section class="portal-requests-card"><div class="portal-card-heading"><span class="portal-card-icon">≡</span><div><h3>My Appointment Requests</h3><p>View the latest status, schedule, and clinic notes for your requests.</p></div><span class="portal-request-count"><?=count($appointments)?> total</span></div>
            <div class="portal-table-wrap"><table><thead><tr><th>Date and time</th><th>Purpose</th><th>Status</th><th>Clinic notes</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($appointments as $a): $visitDate=$a['status']==='Confirmed'&&$a['confirmed_date']?$a['confirmed_date']:$a['appointment_date']; $visitTime=$a['status']==='Confirmed'&&$a['confirmed_time']?$a['confirmed_time']:$a['appointment_time']; ?>
                <tr><td><b><?=h(date('M j, Y',strtotime($visitDate)))?></b><small><?=h(date('g:i A',strtotime($visitTime)))?></small><?php if($a['status']==='Confirmed'&&$a['confirmed_date']):?><small class="portal-table-sub">Clinic visit schedule</small><?php endif;?></td><td><?=h($a['reason'])?></td><td><span class="pill <?=strtolower($a['status']==='Scheduled'?'scheduled':$a['status'])?>"><?=h($appointmentStatusLabels[$a['status']]??$a['status'])?></span></td><td><?=h($a['notes']?:'—')?></td><td><form method="post" onsubmit="return confirm('Delete this appointment request? This cannot be undone.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="delete_request"><input type="hidden" name="appointment_id" value="<?=(int)$a['id']?>"><button class="icon-delete-button" type="submit" aria-label="Delete appointment request" title="Delete appointment request"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v7m6-7v7"/></svg></button></form></td></tr>
            <?php endforeach; ?></tbody></table><?php if(!$appointments):?><div class="portal-empty portal-empty-compact"><h3>No appointment requests yet</h3><p>Your submitted requests will appear here.</p></div><?php endif;?></div>
        </section>
    </section>
</main>
<footer class="portal-footer"><a class="portal-brand" href="#home"><img src="assets/barangay-clinic-logo.png" alt=""><span><b>CarePoint</b><small>Barangay Clinic</small></span></a><p>Community care, connected.</p><a href="#home">Back to top ↑</a></footer>
<script>
(() => {
    const links = [...document.querySelectorAll('.portal-nav-links a[data-section]')];
    const sections = [...document.querySelectorAll('[data-portal-section]')];
    const menuButton = document.querySelector('.portal-menu-toggle');
    const nav = document.querySelector('.portal-nav-links');
    if (menuButton && nav) menuButton.addEventListener('click', () => {
        const open = menuButton.getAttribute('aria-expanded') !== 'true';
        menuButton.setAttribute('aria-expanded', String(open));
        nav.classList.toggle('is-open', open);
    });
    links.forEach(link => link.addEventListener('click', () => {
        links.forEach(item => item.classList.toggle('active', item === link));
        nav?.classList.remove('is-open');
        menuButton?.setAttribute('aria-expanded', 'false');
    }));
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            const visible = entries.filter(entry => entry.isIntersecting).sort((a,b) => b.intersectionRatio-a.intersectionRatio)[0];
            if (!visible) return;
            links.forEach(link => link.classList.toggle('active', link.dataset.section === visible.target.id));
        }, {rootMargin: '-22% 0px -58% 0px', threshold: [0, .1, .35, .6]});
        sections.forEach(section => observer.observe(section));
    }
})();
</script>
</body>
</html>
