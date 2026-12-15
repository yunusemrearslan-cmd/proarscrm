<?php
/** -----------------------------------------------------------
 * Proars Calendar index page
 *
 * Lists ICS subscription links for activities, purchase orders, and both.
 * Each link has a "Copy" button that copies the webcal URL to the clipboard.
 * Tokens can be obtained from modules/calendar/manage_tokens.php.
 *
 * This page supports TWO modes:
 * 1) Token-based: token from query string - works without login
 * 2) Session-based: active user's subscription (original behavior)
 * ------------------------------------------------------------ */

require_once __DIR__ . '/../../config/app.php';

// ---------------------------------------------------------------
// Try token-based mode first (no session required)
// ---------------------------------------------------------------
$token = $_GET['token'] ?? '';
$useTokenMode = !empty($token);

$subscriptionData = null;
$subscriptionToken = '';

if ($useTokenMode) {
    // Token authorization (no session required - token is the credential)

    function base64url_decode(string $data): string|false {
        $base = strtr($data, '-_', '+/');
        $base .= str_repeat('=', (4 - strlen($base) % 4) % 4);
        return base64_decode($base, true);
    }

    $tokenBin = base64url_decode($token);

    if ($tokenBin !== false && strlen($tokenBin) === 32) {
        // Check subscription from token (no session required)
        $pdo = getDBConnection();
        $stmt = $pdo->prepare(
            'SELECT cs.id, cs.user_id, cs.allowed_type, u.is_active
             FROM calendar_subscriptions cs
             JOIN users u ON u.id = cs.user_id
             WHERE cs.token = ? AND cs.revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([$token]);
        $sub = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sub && $sub['is_active']) {
            $subscriptionData = [
                'id' => $sub['id'],
                'user_id' => $sub['user_id'],
                'allowed_type' => $sub['allowed_type'],
            ];
            $subscriptionToken = $token;
        }
    }
}

// If no token-based subscription, fall back to session-based
if ($subscriptionData === null) {
    // Session-based: requires login
    startSecureSession();
    require_once INCLUDES_PATH . 'auth_check.php';

    $pdo = getDBConnection();
    $userId = (int)($_SESSION['user_id'] ?? 0);
    $stmt = $pdo->prepare(
        'SELECT token, allowed_type FROM calendar_subscriptions
         WHERE user_id = ? AND revoked_at IS NULL
         ORDER BY created_at DESC LIMIT 1'
    );
    $stmt->execute([$userId]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($sub) {
        $subscriptionData = [
            'id' => $sub['id'] ?? null,
            'user_id' => $userId,
            'allowed_type' => $sub['allowed_type'] ?? '',
            'token' => $sub['token'] ?? '',
        ];
        $subscriptionToken = $sub['token'] ?? '';
    }
}

// Generate feed URLs using the (possibly token-based) subscription
$base = BASE_URL . '/crm/modules/calendar/ics_generator.php';
$allowedType = $subscriptionData['allowed_type'] ?? '';
$subscriptionToken = $subscriptionToken;

// Generate URLs for each type
$urls = [];
foreach (['activities', 'pos', 'both'] as $type) {
    $typeAllowed = $allowedType;
    $hasAccess = ($typeAllowed === 'both' || $typeAllowed === $type);
    if ($subscriptionData !== null && $hasAccess) {
        $urls[$type] = $base . '?type=' . $type . '&token=' . rawurlencode($subscriptionToken);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Calendar Subscription</title>
    <style>
        body {font-family: Arial, sans-serif; margin: 2rem;}
        ul {list-style: none; padding: 0; margin: 0;}
        li {margin: 0.5rem 0;}
        a {color: #0066cc; text-decoration: none;}
        a:hover {text-decoration: underline;}
        .small {font-size: 0.85em; color: #666;}
        .copy-btn {
            float: right;
            margin-left: 0.5rem;
            padding: 0.2rem 0.5rem;
            background: #e2e6ea;
            border: 1px solid #bcc0c8;
            border-radius: 3px;
            font-size: 0.85em;
            cursor: pointer;
        }
        .copy-btn:hover {background: #d6daca;}
        .copied {background: #c8e6c9; color: #2e7d32;}
    </style>
</head>
<body>

<h1>Calendar Subscription</h1>

<p>Copy the following <code>webcal://</code> links into Outlook, Google Calendar, or any other calendar application. Each link requires a valid subscription token obtained from the <a href="?module=calendar/settings">Subscription Management</a> page.</p>

<!-- Calendar feed links -->
<ul>
    <?php if ($urls['activities']): ?>
    <li>
        <a href="<?= $urls['activities'] ?>"> Activities (webcal) </a>
        <button class="copy-btn" data-url="<?= $urls['activities'] ?>">Kopyala</button>
        <span class="small">(your token)</span>
    </li>
    <?php else: ?>
    <li>
        <span>Activities feed: <a href="?module=calendar/settings">generate a token first</a></span>
    </li>
    <?php endif; ?>
    <?php if ($urls['pos']): ?>
    <li>
        <a href="<?= $urls['pos'] ?>"> Purchase Orders (webcal) </a>
        <button class="copy-btn" data-url="<?= $urls['pos'] ?>">Kopyala</button>
        <span class="small">(your token)</span>
    </li>
    <?php else: ?>
    <li>
        <span>POs feed: <a href="?module=calendar/settings">generate a token first</a></span>
    </li>
    <?php endif; ?>
    <?php if ($urls['both']): ?>
    <li>
        <a href="<?= $urls['both'] ?>"> Both (activities & POs) (webcal) </a>
        <button class="copy-btn" data-url="<?= $urls['both'] ?>">Kopyala</button>
        <span class="small">(your token)</span>
    </li>
    <?php else: ?>
    <li>
        <span>Both feed: <a href="?module=calendar/settings">generate a token first</a></span>
    </li>
    <?php endif; ?>
</ul>

<p class="small">If you haven't subscribed yet, visit the <a href="?module=calendar/settings">Subscription Management</a> page and use the "Generate new token" section to create your token.</p>

</body>
</html>