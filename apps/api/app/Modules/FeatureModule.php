<?php

namespace App\Modules;

/**
 * 一個外部 API 整合模組。每個模組 = 一個可訂閱 feature。
 * 新增整合 = 實作這個介面 + 在 ModuleRegistry 註冊;dbap/front 不改碼(features:sync 自動帶入)。
 */
interface FeatureModule
{
    /** 模組代碼(= features.code,公開端點 /v1/{code})。 */
    public function code(): string;

    /**
     * CONTRACTS §2.3 manifest:code/name/version/unit/mode/cost_weight/input_schema/output_schema。
     *
     * input_schema 是 JSON Schema,每次呼叫前由 InputValidator 驗證(不合回 422,不計量)。
     * 用 PHP 陣列寫時,**空物件要寫 `(object) []`**:`[]` 會被 json_encode 成陣列,schema 就無效了。
     */
    public function manifest(): array;

    /** sync = 同步回結果(200);async = 入 queue(202 + job_id)。 */
    public function isSync(): bool;

    /** 依輸入算計量單位數(字數 / 次數 / 分鐘…),供配額與計費。 */
    public function measure(array $input): int;

    /** 實際呼叫外部 API。回傳結果陣列(對應 manifest output_schema)。 */
    public function handle(array $input): array;
}
