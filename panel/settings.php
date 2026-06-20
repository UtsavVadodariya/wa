<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();

$active = 'settings';

$tabs = [
    'general'    => ['label' => 'General',           'icon' => 'bi-sliders'],
    'users'      => ['label' => 'Users',             'icon' => 'bi-person-badge'],
    'partners'   => ['label' => 'Partners',          'icon' => 'bi-people'],
    'interest'   => ['label' => 'Interest Runs',     'icon' => 'bi-percent'],
    'statuses'   => ['label' => 'Lead Statuses',     'icon' => 'bi-flag'],
    'sources'    => ['label' => 'Lead Sources',      'icon' => 'bi-tag'],
    'categories' => ['label' => 'Expense Categories','icon' => 'bi-bookmarks'],
];

$tab = $_GET['tab'] ?? 'general';
if (!isset($tabs[$tab])) $tab = 'general';

$title = 'Settings · ' . $tabs[$tab]['label'];

$partialFile = __DIR__ . "/includes/settings/_{$tab}.php";

// POST handlers live inside each partial — but they need to run BEFORE header output
// so flash redirects work. We'll buffer the partial.
ob_start();
require $partialFile;
$tabHtml = ob_get_clean();

include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Settings</h4>
</div>

<ul class="nav nav-pills flex-wrap gap-2 mb-3">
  <?php foreach ($tabs as $key => $t): ?>
    <li class="nav-item">
      <a class="nav-link <?= $tab === $key ? 'active' : 'bg-white text-body border' ?>"
         href="<?= url('settings.php?tab=' . $key) ?>">
        <i class="bi <?= e($t['icon']) ?>"></i> <?= e($t['label']) ?>
      </a>
    </li>
  <?php endforeach; ?>
</ul>

<?= $tabHtml ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
