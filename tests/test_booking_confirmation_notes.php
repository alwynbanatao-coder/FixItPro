<?php
// Render the actual confirmation branch with synthetic data and no app bootstrap.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require_once __DIR__ . '/../includes/svg_icons.php';
define('BASE_URL', '');

function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

$source = file_get_contents(__DIR__ . '/../customer/book.php');
$marker = '<?php if ($confirmedBooking): ?>';
$start = $source === false ? false : strpos($source, $marker);
$end = $start === false ? false : strpos($source, "\n<?php else: ?>", $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Booking confirmation template boundary not found.');
}
$start += strlen($marker);
$template = substr($source, $start, $end - $start);

$fixture = [
    'id' => 42,
    'status' => 'pending',
    'category_name' => 'Synthetic service',
    'worker_name' => 'Synthetic worker',
    'scheduled_at' => '2026-11-10 10:00:00',
    'estimated_duration_hours' => 2,
    'hourly_rate_snapshot' => 300,
    'minimum_billable_hours_snapshot' => 1,
    'estimated_labor_cost' => 600,
    'address' => 'Synthetic address',
];

$cases = [
    'NULL' => [null, ''],
    'empty' => ['', ''],
    'non-empty' => ["  Check <panel> & \"switch\"\nSecond line  ", "  Check &lt;panel&gt; &amp; &quot;switch&quot;\nSecond line  "],
];

foreach ($cases as $label => [$notes, $expected]) {
    $confirmedBooking = $fixture + ['notes' => $notes];
    ob_start();
    try {
        eval('?>' . $template);
        $html = ob_get_contents();
    } finally {
        ob_end_clean();
    }

    if (!preg_match('~Job Description / Notes</div>\s*<div\b[^>]*>(.*?)</div>~s', $html, $match)
        || $match[1] !== $expected || !str_contains($html, 'View in My Bookings')) {
        throw new RuntimeException("Confirmation rendering failed for $label notes.");
    }
    echo "PASS: Booking confirmation with $label notes.\n";
}
