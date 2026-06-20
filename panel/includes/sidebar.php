<?php
$nav = [
    ['dashboard',  'Dashboard',   'bi-speedometer2', url('dashboard.php')],
    ['leads',      'Leads',       'bi-people-fill',  url('leads.php')],
    ['followups',  'Follow-ups',  'bi-bell',         url('followups.php')],
    ['whatsapp',   'WhatsApp',    'bi-whatsapp',     url('wa-sessions.php')],
    ['accounts',   'Accounts',    'bi-cash-coin',    url('accounts.php')],
    ['partners',   'Partners',    'bi-building',     url('partners.php')],
    ['settings',   'Settings',    'bi-gear',         url('settings.php')],
];
?>
<aside class="app-sidebar d-none d-lg-flex flex-column">
  <div class="sidebar-section-label">Workspace</div>
  <ul class="nav flex-column gap-1">
    <?php foreach ($nav as [$key, $label, $icon, $href]): ?>
      <li class="nav-item">
        <a class="nav-link sidebar-link <?= $active === $key ? 'active' : '' ?>" href="<?= e($href) ?>">
          <i class="bi <?= e($icon) ?>"></i>
          <span><?= e($label) ?></span>
        </a>
      </li>
    <?php endforeach; ?>
  </ul>

  <div class="mt-auto pt-3 sidebar-footer">
    <div class="small text-muted px-2">v0.1 · <?= date('Y') ?></div>
  </div>
</aside>

<!-- Mobile offcanvas -->
<div class="offcanvas offcanvas-start app-offcanvas" tabindex="-1" id="sideMenu">
  <div class="offcanvas-header">
    <h6 class="offcanvas-title mb-0 d-flex align-items-center gap-2">
      <img src="<?= e(logo_url()) ?>" alt="<?= e(company_name()) ?>" class="brand-logo">
      <span><?= e(company_name()) ?></span>
    </h6>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="offcanvas-body p-3">
    <ul class="nav flex-column gap-1">
      <?php foreach ($nav as [$key, $label, $icon, $href]): ?>
        <li class="nav-item">
          <a class="nav-link sidebar-link <?= $active === $key ? 'active' : '' ?>" href="<?= e($href) ?>">
            <i class="bi <?= e($icon) ?>"></i>
            <span><?= e($label) ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</div>
