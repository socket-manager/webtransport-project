<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use App\Enums\SendType;
use App\UnitParameter\ParameterForWebtransport;


/**
 * プロトコルUNIT（CONNECTキュー）
 * 
 * @property string $payload ペイロード
 * @property SendType $send_type 送信時のデータタイプ
 */
trait HasProtocolConnectQueueEchoClient
{
    use HasProtocolConnectQueue;

    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コネクション完了時の処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    protected function connected(ParameterForWebtransport $p_param)
    {
        if(is_array($this->payload))
        {
            printf("send data[".print_r($this->payload, true)."]\n");
        }
        else
        {
            printf("send data[{$this->payload}]\n");
        }
        if($this->send_type === SendType::STREAM_BIDI)
        {
            $p_param->createBidirectionalStream($this->payload);
        }
        else
        if($this->send_type === SendType::STREAM_UNI)
        {
            $p_param->createUnidirectionalStream($this->payload);
        }
        else
        {
            $p_param->setDatagram($this->payload);
        }
    }
}
