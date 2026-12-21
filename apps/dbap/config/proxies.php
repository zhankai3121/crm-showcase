<?php

// 受信任反代清單。dbap 經 cloudflared → Vite proxy(xfwd)轉入,需信任該 proxy 才能從
// X-Forwarded-For 取到真實客戶端 IP(登入 throttle 按 IP / audit / 異常偵測 multi_ip)。
//
// ⚠️ 這個值一定要在 config 檔讀,不能放 bootstrap/app.php 的 withMiddleware closure:
// 該 closure 在 HttpKernel resolve 時就跑(LoadEnvironmentVariables 之前),且 `artisan serve`
// 會把 TRUSTED_PROXIES 從 worker 的 process env 濾掉 → 在那裡 env() 永遠是空的,trustProxies
// 形同虛設。config 檔的 env() 在載入(或 config:cache 烘檔)時求值,兩種情形都正確。
// 套用點在 App\Providers\AppServiceProvider::boot()。
//
// 空字串 = 不信任任何 proxy(用直連來源 IP);'*' = 信任所有(僅當入口只有可信 LB);
// 其餘為 IP/CIDR 逗號分隔(如 172.16.0.0/12,192.168.0.0/16)。

$raw = trim((string) env('TRUSTED_PROXIES', ''));

return [
    'trusted' => $raw === '' ? null : $raw,
];
