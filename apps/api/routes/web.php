<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// /health 刻意不放這裡:web 群組會掛 session / cookie 中介層,相依壞掉時例外會在
// 中介層就拋出,健康檢查回 500 而不是帶 check 名稱的 503。
// 註冊在 bootstrap/app.php 的 then() 裡(無中介層)。
