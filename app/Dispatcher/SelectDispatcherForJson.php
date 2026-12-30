<?php
/**
 * ディスパッチャー専用のクラス
 * 
 */

namespace App\Dispatcher;


/**
 * コマンドキューの取得
 *
 * "FramingType::JSON"タイプ
 */
class SelectDispatcherForJson extends SelectDispatcher
{
    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * ディスパッチャー（デフォルト）
     *
     * @param mixed $p_msg アンシリアライズ済のデータ
     * @return ?string コマンドUNITのキュー名
     */
    protected function normal($p_msg)
    {
        return $p_msg['cmd'];
    }
}
