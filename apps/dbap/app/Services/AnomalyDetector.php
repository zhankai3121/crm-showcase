<?php

namespace App\Services;

use App\Models\AnomalyEvent;
use App\Models\UsageRecord;
use Illuminate\Support\Carbon;

/**
 * 異常偵測(#9)。掃 usage_records 產出 anomaly_events,儀表板讀 recent_anomalies。
 *
 * 目前實作(僅用現有欄位,不動 api↔dbap 契約):
 *   - high_error:短窗內某金鑰失敗率過高(failed/total)。
 *   - spike:某金鑰近 24h 用量遠高於前 baseline 天的每日均值。
 *   - multi_ip:某金鑰短窗內來源 IP 數過多(疑金鑰外洩共用)。
 * geo 需 IP 對地理位置(GeoIP DB,外部相依)——留待後續。
 *
 * 去重:同金鑰同類型若已有「未解決(resolved_at null)」事件在 cooldown 內,跳過不重複開。
 */
class AnomalyDetector
{
    /** 掃描並落地異常。回傳新開事件數。 */
    public function scan(): int
    {
        return $this->detectHighError() + $this->detectSpike() + $this->detectMultiIp();
    }

    /** multi_ip:近 multi_ip_window_min 分鐘內,某金鑰的不重複來源 IP 數超標。 */
    private function detectMultiIp(): int
    {
        $windowMin = (int) config('services.anomaly.multi_ip_window_min', 60);
        $warn = (int) config('services.anomaly.multi_ip_warn', 5);
        $crit = (int) config('services.anomaly.multi_ip_crit', 10);

        $since = Carbon::now()->subMinutes($windowMin);

        $rows = UsageRecord::query()
            ->where('occurred_at', '>=', $since)
            ->whereNotNull('ip_address')
            ->selectRaw('api_key_id, count(distinct ip_address) as ips')
            ->groupBy('api_key_id')
            ->havingRaw('count(distinct ip_address) >= ?', [$warn])
            ->get();

        $created = 0;
        foreach ($rows as $r) {
            $distinct = (int) $r->ips;
            $severity = $distinct >= $crit ? 'critical' : 'warning';
            $created += $this->open((int) $r->api_key_id, 'multi_ip', $severity, [
                'window_min' => $windowMin,
                'distinct_ips' => $distinct,
            ]);
        }

        return $created;
    }

    /** high_error:近 error_window_min 分鐘內,樣本量足夠且失敗率超標的金鑰。 */
    private function detectHighError(): int
    {
        $windowMin = (int) config('services.anomaly.error_window_min', 60);
        $minSample = (int) config('services.anomaly.error_min_sample', 20);
        $warn = (float) config('services.anomaly.error_warn', 0.3);
        $crit = (float) config('services.anomaly.error_crit', 0.6);

        $since = Carbon::now()->subMinutes($windowMin);

        $rows = UsageRecord::query()
            ->where('occurred_at', '>=', $since)
            ->selectRaw('api_key_id, count(*) as total, sum(status = ?) as failed', ['failed'])
            ->groupBy('api_key_id')
            ->havingRaw('count(*) >= ?', [$minSample])
            ->get();

        $created = 0;
        foreach ($rows as $r) {
            $total = (int) $r->total;
            $failed = (int) $r->failed;
            $rate = $total > 0 ? $failed / $total : 0.0;
            if ($rate < $warn) {
                continue;
            }

            $severity = $rate >= $crit ? 'critical' : 'warning';
            $created += $this->open((int) $r->api_key_id, 'high_error', $severity, [
                'window_min' => $windowMin,
                'total' => $total,
                'failed' => $failed,
                'error_rate' => round($rate, 4),
            ]);
        }

        return $created;
    }

    /** spike:近 24h 成功用量 > spike_factor × 前 baseline 天每日均值,且高於 floor。 */
    private function detectSpike(): int
    {
        $factor = (float) config('services.anomaly.spike_factor', 3.0);
        $baselineDays = (int) config('services.anomaly.spike_baseline_days', 7);
        $minUnits = (int) config('services.anomaly.spike_min_units', 1000);

        $now = Carbon::now();
        $dayAgo = $now->copy()->subDay();
        $baselineStart = $now->copy()->subDays($baselineDays + 1);

        // 近 24h 每金鑰成功用量。
        $today = UsageRecord::query()
            ->where('status', 'success')
            ->where('occurred_at', '>=', $dayAgo)
            ->selectRaw('api_key_id, sum(units) as units')
            ->groupBy('api_key_id')
            ->pluck('units', 'api_key_id');

        if ($today->isEmpty()) {
            return 0;
        }

        // baseline 期間(前 baselineDays 天,不含近 24h)每金鑰成功用量。
        $baseline = UsageRecord::query()
            ->where('status', 'success')
            ->whereBetween('occurred_at', [$baselineStart, $dayAgo])
            ->selectRaw('api_key_id, sum(units) as units')
            ->groupBy('api_key_id')
            ->pluck('units', 'api_key_id');

        $created = 0;
        foreach ($today as $keyId => $units) {
            $todayUnits = (int) $units;
            if ($todayUnits < $minUnits) {
                continue;
            }

            $avgDaily = ((int) ($baseline[$keyId] ?? 0)) / max(1, $baselineDays);
            // 無歷史 baseline(新金鑰)不判 spike,避免誤報。
            if ($avgDaily <= 0) {
                continue;
            }
            if ($todayUnits <= $factor * $avgDaily) {
                continue;
            }

            $ratio = $todayUnits / $avgDaily;
            $severity = $ratio >= $factor * 2 ? 'critical' : 'warning';
            $created += $this->open((int) $keyId, 'spike', $severity, [
                'today_units' => $todayUnits,
                'baseline_avg_daily' => round($avgDaily, 2),
                'ratio' => round($ratio, 2),
                'factor' => $factor,
            ]);
        }

        return $created;
    }

    /**
     * 開一筆異常(去重)。同金鑰同類型在 cooldown 內已有未解決事件 → 跳過回 0,否則建立回 1。
     *
     * @param  array<string, mixed>  $detail
     */
    private function open(int $apiKeyId, string $type, string $severity, array $detail): int
    {
        $cooldownHours = (int) config('services.anomaly.cooldown_hours', 24);

        $exists = AnomalyEvent::query()
            ->where('api_key_id', $apiKeyId)
            ->where('type', $type)
            ->whereNull('resolved_at')
            ->where('created_at', '>=', Carbon::now()->subHours($cooldownHours))
            ->exists();

        if ($exists) {
            return 0;
        }

        AnomalyEvent::create([
            'api_key_id' => $apiKeyId,
            'type' => $type,
            'severity' => $severity,
            'detail' => $detail,
        ]);

        return 1;
    }
}
