<?php
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm;charset=utf8mb4", "root", "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$hash = password_hash('QaTemp!2026', PASSWORD_DEFAULT);
$pdo->prepare("DELETE FROM users WHERE username = 'qa_temp'")->execute();
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES ('qa_temp', 'qa_temp@proars.local', ?, 'QA Temp', 'admin', 1)")->execute([$hash]);
echo "qa_temp eklendi, id=", $pdo->lastInsertId(), "\n";
