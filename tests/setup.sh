#!/bin/bash
# setup.sh VERSION FOLDER : a fresh ProcessWire of that version with the site profile "blank", on MySQL at 127.0.0.1 (root, root), as its installer leaves it
set -euo pipefail
v=$1; f=$2
curl -sSfL "https://github.com/processwire/processwire/archive/$v.tar.gz" | tar xz
mv processwire-* "$f"; cd "$f"; mv site-blank site
mysql -h127.0.0.1 -uroot -proot -e 'create database pw default character set utf8mb4'
if [ ! -f wire/core/install.sql ]; then # newer versions install themselves from the command line
  php install.php --json '{"dbName":"pw","dbUser":"root","dbPass":"root","dbHost":"127.0.0.1","username":"boss","userpass":"Test12345!","httpHosts":["localhost:8097","127.0.0.1:8097"],"admin_name":"processwire","timezone":"Europe/Amsterdam"}'
  exit
fi
cat > /tmp/import.php <<'P'
<?php namespace ProcessWire; // as install.php does it
require 'wire/core/WireDatabaseBackup.php';
$b = new WireDatabaseBackup();
$b->setDatabase(new \PDO('mysql:host=127.0.0.1;dbname=pw;charset=utf8mb4', 'root', 'root'));
$ok = $b->restoreMerge('wire/core/install.sql', 'site/install/install.sql', ['findReplaceCreateTable' => ['ENGINE=MyISAM' => 'ENGINE=InnoDB', 'CHARSET=utf8;' => 'CHARSET=utf8mb4;', '(255)' => '(191)', '(250)' => '(191)']]);
print_r($b->errors()); exit($ok ? 0 : 1);
P
php /tmp/import.php
mkdir -p site/assets/{cache,logs,sessions,files}; [ -d site/install/files ] && cp -r site/install/files/. site/assets/files/
cat >> site/config.php <<'P'

$config->dbHost = '127.0.0.1';
$config->dbName = 'pw';
$config->dbUser = 'root';
$config->dbPass = 'root';
$config->dbPort = '3306';
$config->dbCharset = 'utf8mb4';
$config->userAuthSalt = 'only for this test';
$config->tableSalt = 'only for this test too';
$config->timezone = 'Europe/Amsterdam';
$config->defaultAdminTheme = 'AdminThemeUikit';
$config->installed = 1700000000;
$config->httpHosts = array('localhost:8097', '127.0.0.1:8097');
$config->debug = true;
P
cat > /tmp/boss.php <<'P'
<?php namespace ProcessWire;
include $argv[1] . '/index.php';
$u = $users->get(41); $u->of(false); $u->name = 'boss'; $u->pass = 'Test12345!'; $u->save();
$u->of(false); $u->addRole('superuser'); if(!$u->isGuest() && $modules->isInstalled('AdminThemeUikit')) $u->admin_theme = 'AdminThemeUikit'; $u->save();
echo $config->version, ' ', $u->name, "\n";
P
php /tmp/boss.php "$PWD"
