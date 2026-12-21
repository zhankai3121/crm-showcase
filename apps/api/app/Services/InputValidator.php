<?php

namespace App\Services;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;

/**
 * 依模組 manifest 的 input_schema 驗證請求內容(D3)。
 *
 * 模組的 measure() / handle() 相信輸入長得跟 schema 一樣;不先驗的話,
 * 缺欄位會變成 0 字計費、型別錯會變成 500,而且每種模組各自出錯的方式都不一樣。
 * 驗證失敗回 422 invalid_input,details 列出每個錯誤的位置與原因。
 */
class InputValidator
{
    /** 一次最多回幾個錯誤:夠客戶一次改完,又不會把回應撐大。 */
    private const MAX_ERRORS = 10;

    /**
     * @param  array<string, mixed>|null  $schema  manifest 的 input_schema;null = 模組沒宣告,不驗
     * @return list<array{path: string, message: string}> 空陣列 = 通過
     */
    public function validate(?array $schema, string $rawBody): array
    {
        if ($schema === null || $schema === []) {
            return [];
        }

        // schema 是用 JSON 物件語意寫的,所以輸入也要照 JSON 解(物件 → stdClass),
        // 否則 PHP 的空陣列 [] 分不出是物件還是陣列。
        $data = trim($rawBody) === '' ? new stdClass : json_decode($rawBody);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [['path' => '/', 'message' => '請求內容不是合法的 JSON。']];
        }

        $validator = new Validator;
        $validator->setMaxErrors(self::MAX_ERRORS);

        $result = $validator->validate($data, (string) json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $error = $result->error();
        if ($error === null) {
            return [];
        }

        $details = [];
        foreach ((new ErrorFormatter)->format($error, true) as $path => $messages) {
            foreach ((array) $messages as $message) {
                $details[] = ['path' => (string) $path, 'message' => (string) $message];
            }
        }

        return $details;
    }
}
