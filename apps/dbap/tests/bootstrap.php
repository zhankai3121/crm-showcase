<?php

/*
 * 測試啟動:把 phpunit.xml 的 <env> 設定同步到 $_SERVER。
 *
 * 為什麼需要這一步:PHPUnit 的 force="true" 只寫 $_ENV 與 putenv();
 * 而 Laravel 的 Env repository 讀取順序是 **$_SERVER 優先**。容器用 env_file 注入的
 * DB_CONNECTION / DB_DATABASE 同時存在於 $_SERVER,於是 phpunit 的設定被蓋過去——
 * 測試會安靜地打到開發資料庫(而且 RefreshDatabase 會嘗試把它清空)。
 */
require __DIR__.'/../vendor/autoload.php';

foreach ($_ENV as $key => $value) {
    $_SERVER[$key] = $value;
}
