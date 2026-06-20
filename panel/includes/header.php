<?php
$me = auth_user();
$active = $active ?? '';
$title  = $title  ?? 'EASYWAY Panel';
?>
<!doctype html>
<html lang="en" data-bs-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · <?= e(company_name()) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= e(logo_url()) ?>">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
</head>
<body>

<nav class="app-navbar sticky-top">
  <div class="d-flex align-items-center px-3 py-2 gap-2">
    <button class="btn btn-ghost d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#sideMenu">
      <i class="bi bi-list"></i>
    </button>
    <a class="navbar-brand d-flex align-items-center gap-2" href="<?= url('dashboard.php') ?>">
      <img src="<?= e(logo_url()) ?>" alt="<?= e(company_name()) ?>" class="brand-logo">
      <span class="fw-semibold"><?= e(company_name()) ?></span>
    </a>
    <div class="ms-auto d-flex align-items-center gap-2">
      <span class="user-chip d-none d-md-inline-flex">
        <span class="avatar"><?= e(strtoupper(substr($me['name'] ?? '?', 0, 1))) ?></span>
        <span class="small"><?= e($me['name'] ?? '') ?></span>
      </span>
      <a href="<?= url('logout.php') ?>" class="btn btn-sm btn-ghost" title="Logout">
        <i class="bi bi-box-arrow-right"></i>
      </a>
    </div>
  </div>
</nav>

<div class="app-shell d-flex">
  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="app-main flex-grow-1 p-3 p-md-4">

    <?php foreach (flash_pop() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
        <?= e($f['msg']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endforeach; pop_old(); ?>
