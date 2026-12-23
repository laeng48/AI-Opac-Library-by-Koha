<?php

declare(strict_types=1);

$base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
header('Location: ' . $base . '/public/', true, 302);
exit;
