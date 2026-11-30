<?php
declare(strict_types=1);
/** CI-only environment inventory. No DSN, credentials, data or host identifiers. */
require_once __DIR__.'/../src/bootstrap.php';
if(PHP_SAPI!=='cli')throw new LogicException('CLI only.');
$extensions=[];
foreach(get_loaded_extensions() as $name)$extensions[$name]=phpversion($name)?:'bundled';
ksort($extensions,SORT_STRING);
$version=db()->query('SELECT VERSION()')->fetchColumn();
if(!is_string($version)||$version==='')throw new RuntimeException('Database version unavailable.');
echo json_encode(['scope'=>'CI server PHP and database environment','php'=>PHP_VERSION,'extensions'=>$extensions,
    'database'=>$version,'openssl'=>OPENSSL_VERSION_TEXT],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
