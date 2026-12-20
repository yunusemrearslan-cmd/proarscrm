<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
// GD extension health check
$gdOk = extension_loaded('gd');
$extDir = ini_get('extension_dir');
$iniFile = ini_get('php_ini_path') ?: 'default';
$gdVer = gd_info();
$gdFeatures = $gdVer['GD Version'] ?? 'unknown';
$fontSupport = $gdVer['FreeType Support'] ? 'yes' : 'no';

echo "GD Extension Health Check\n";
echo "========================\n";
echo "GD Loaded: " . ($gdOk ? 'YES' : 'NO') . "\n";
echo "Extension Dir: $extDir\n";
echo "PHP ini: $iniFile\n";
echo "GD Version: $gdFeatures\n";
echo "FreeType Support: $fontSupport\n";
echo "\n";
if ($gdOk) {
    echo "Status: GD extension is properly configured and loaded.\n";
} else {
    echo "Status: GD extension is NOT loaded. Check php.ini extension=gd setting.\n";
}