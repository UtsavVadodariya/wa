<?php /* Shared WhatsApp sub-navigation. Set $waTab before including. */ ?>
<ul class="nav nav-pills flex-wrap gap-2 mb-3">
  <li class="nav-item">
    <a class="nav-link <?= ($waTab ?? '') === 'sessions' ? 'active' : 'bg-white text-body border' ?>" href="<?= url('wa-sessions.php') ?>">
      <i class="bi bi-phone"></i> Sessions
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= ($waTab ?? '') === 'templates' ? 'active' : 'bg-white text-body border' ?>" href="<?= url('wa-templates.php') ?>">
      <i class="bi bi-card-text"></i> Templates
    </a>
  </li>
  <li class="nav-item">
    <a class="nav-link <?= ($waTab ?? '') === 'campaigns' ? 'active' : 'bg-white text-body border' ?>" href="<?= url('wa-campaigns.php') ?>">
      <i class="bi bi-megaphone"></i> Campaigns
    </a>
  </li>
</ul>
