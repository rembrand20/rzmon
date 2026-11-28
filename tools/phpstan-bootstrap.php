<?php
// Voor PHPStan (1.143.0): de constanten en functies uit bootstrap.php bekendmaken, zonder database of config
define('SM_ROOT', dirname(__DIR__));
define('RZMON_VERSION', '0.0.0');
define('AGENT_WIN_LATEST', '0.0.0');   // 1.369.1: in bootstrap.php berekend (wat er gebouwd is), dat ziet PHPStan niet
