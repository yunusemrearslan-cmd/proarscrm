<?php
/**
 * Proars CRM - Portal çıkışı
 */
require_once __DIR__ . '/includes/bootstrap.php';

portalLogout();
portalSetFlash('Çıkış yapıldı.', 'success');
redirect('index.php');
