<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 控制平面(dbap)暫時不可用:連不上、逾時、或回 5xx。
 *
 * 必須和「金鑰無效」分開:混在一起的話,快照剛過期又恰好碰上 dbap 重啟的客戶會收到
 * 401「金鑰無效」,以為金鑰被撤而去輪換金鑰;監控上也看不出這是依賴故障(P1-4)。
 */
class UpstreamUnavailable extends RuntimeException {}
