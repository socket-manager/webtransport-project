<?php
/**
 * ディスパッチャー専用のクラス
 * 
 */

namespace App\Dispatcher;

use App\CommandUnits\CommandForWebtransportEchoServerQueueEnum;
use App\CommandUnits\CommandForPureLatencyBenchmarkQueueEnum;
use App\CommandUnits\CommandForStressTestQueueEnum;

/**
 * コマンドキューの取得
 *
 * "FramingType::LENGTH_PREFIX"タイプ
 */
class SelectDispatcherForLengthPrefix extends SelectDispatcher
{
    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * ディスパッチャー（エコーサーバータイプ）
     *
     * @param mixed $p_msg アンシリアライズ済のデータ
     * @return ?string コマンドUNITのキュー名
     */
    protected function echo($p_msg)
    {
        return CommandForWebtransportEchoServerQueueEnum::ECHO->value;
    }
}
