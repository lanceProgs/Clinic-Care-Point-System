<?php
$pdo = db();
$reportMonthStart = date('Y-m-01');
$reportNextMonth = date('Y-m-01', strtotime('first day of next month'));
$visitSummaryQuery = $pdo->prepare('SELECT COUNT(*) AS visits,COUNT(DISTINCT patient_id) AS patients FROM medical_records WHERE visit_date>=? AND visit_date<?');
$visitSummaryQuery->execute([$reportMonthStart, $reportNextMonth]);
$visitSummary = $visitSummaryQuery->fetch();
$appointmentSummaryQuery = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE COALESCE(confirmed_date,appointment_date)>=? AND COALESCE(confirmed_date,appointment_date)<?');
$appointmentSummaryQuery->execute([$reportMonthStart, $reportNextMonth]);
$appointmentSummary = (int)$appointmentSummaryQuery->fetchColumn();
$serviceSummaryQuery = $pdo->prepare('SELECT COUNT(*) AS sessions,COALESCE(SUM(patient_count),0) AS patients_seen FROM physician_logs WHERE log_date>=? AND log_date<?');
$serviceSummaryQuery->execute([$reportMonthStart, $reportNextMonth]);
$serviceSummary = $serviceSummaryQuery->fetch();

$chartStart = date('Y-m-01', strtotime('-5 months', strtotime($reportMonthStart)));
$chartEnd = date('Y-m-01', strtotime('first day of next month', strtotime($reportMonthStart)));
$monthlyChart = [];
for ($monthOffset = 5; $monthOffset >= 0; $monthOffset--) {
    $monthDate = date('Y-m-01', strtotime("-$monthOffset months", strtotime($reportMonthStart)));
    $monthKey = date('Y-m', strtotime($monthDate));
    $monthlyChart[$monthKey] = ['label'=>date('M', strtotime($monthDate)), 'visits'=>0, 'patients'=>0, 'appointments'=>0, 'sessions'=>0, 'patients_seen'=>0];
}
$visitChartQuery = $pdo->prepare("SELECT DATE_FORMAT(visit_date,'%Y-%m') AS month_key,COUNT(*) AS visits,COUNT(DISTINCT patient_id) AS patients FROM medical_records WHERE visit_date>=? AND visit_date<? GROUP BY month_key");
$visitChartQuery->execute([$chartStart,$chartEnd]);
foreach ($visitChartQuery->fetchAll() as $row) {
    if (isset($monthlyChart[$row['month_key']])) {
        $monthlyChart[$row['month_key']]['visits'] = (int)$row['visits'];
        $monthlyChart[$row['month_key']]['patients'] = (int)$row['patients'];
    }
}
$appointmentChartQuery = $pdo->prepare("SELECT DATE_FORMAT(COALESCE(confirmed_date,appointment_date),'%Y-%m') AS month_key,COUNT(*) AS total FROM appointments WHERE COALESCE(confirmed_date,appointment_date)>=? AND COALESCE(confirmed_date,appointment_date)<? GROUP BY month_key");
$appointmentChartQuery->execute([$chartStart,$chartEnd]);
foreach ($appointmentChartQuery->fetchAll() as $row) if (isset($monthlyChart[$row['month_key']])) $monthlyChart[$row['month_key']]['appointments'] = (int)$row['total'];
$serviceChartQuery = $pdo->prepare("SELECT DATE_FORMAT(log_date,'%Y-%m') AS month_key,COUNT(*) AS sessions,COALESCE(SUM(patient_count),0) AS patients_seen FROM physician_logs WHERE log_date>=? AND log_date<? GROUP BY month_key");
$serviceChartQuery->execute([$chartStart,$chartEnd]);
foreach ($serviceChartQuery->fetchAll() as $row) {
    if (isset($monthlyChart[$row['month_key']])) {
        $monthlyChart[$row['month_key']]['sessions'] = (int)$row['sessions'];
        $monthlyChart[$row['month_key']]['patients_seen'] = (int)$row['patients_seen'];
    }
}
$chartMetrics = [
    'visits' => 'Health Visits',
    'patients' => 'Patients Served',
    'appointments' => 'Appointments',
    'sessions' => 'Service Sessions',
    'patients_seen' => 'Patients Seen',
];
?>
<section class="panel monthly-report-panel">
    <div class="panel-heading"><div><h3>Monthly Health Reports</h3><p>Summary of clinic activities and healthcare services. &middot; <?=h(date('F Y'))?></p></div></div>
    <div class="monthly-report-grid">
        <article><span>Health visits</span><b><?= (int)$visitSummary['visits'] ?></b><small>Consultations recorded</small></article>
        <article><span>Patients served</span><b><?= (int)$visitSummary['patients'] ?></b><small>Unique patients with visits</small></article>
        <article><span>Appointments</span><b><?=$appointmentSummary?></b><small>Scheduled this month</small></article>
        <article><span>Service sessions</span><b><?= (int)$serviceSummary['sessions'] ?></b><small>Physician log entries</small></article>
        <article><span>Patients seen</span><b><?= (int)$serviceSummary['patients_seen'] ?></b><small>Reported in physician logs</small></article>
    </div>
    <div class="monthly-metric-grid">
        <?php foreach ($chartMetrics as $metricKey => $metricLabel):
            $metricMax = max(1, ...array_column($monthlyChart, $metricKey)); ?>
            <section class="monthly-metric-chart">
                <h4><?=h($metricLabel)?></h4>
                <div class="monthly-metric-bars">
                    <?php foreach ($monthlyChart as $monthData): $value = (int)$monthData[$metricKey]; ?>
                        <div class="monthly-metric-column" title="<?=h($monthData['label'])?>: <?=h($value)?>">
                            <b><?=h($value)?></b><i style="height:<?=$value ? max(2, round($value / $metricMax * 100, 1)) : 0?>%"></i><small><?=h($monthData['label'])?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p>Last six months</p>
            </section>
        <?php endforeach; ?>
    </div>
</section>
