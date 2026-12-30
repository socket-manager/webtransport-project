<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use FFI;
use SplQueue;

use App\Enums\Role;
use App\UnitParameter\ParameterForWebtransport;


/**
 * プロトコルUNIT（CLOSEキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 * @property mixed $framing_send_buff アロケーションフリーフレーミング送信バッファ
 * @property mixed $send_framing_max_size アロケーションフリーフレーミングサイズ（送信用）
 */
trait HasProtocolCloseQueue
{
    //--------------------------------------------------------------------------
    // プロトタイプ宣言
    //--------------------------------------------------------------------------

    /**
     * 送信パケットの抽出（CIDマイグレーションを含む）
     * 
     * @param ParameterForWebtransport $p_param 共有基盤インスタンス
     * @param Role $p_role SERVER or CLIENT
     * @param FFI $p_ffi FFI インスタンス
     * @param mixed $p_conn quiche 接続子
     * @param SplQueue $p_tx_queue 送信バッファ
     */
    abstract private function resolveQuicSendPacket(ParameterForWebtransport $p_param, Role $p_role, FFI $p_ffi, $p_conn, SplQueue $p_tx_queue);


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * 切断処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function closeStart(ParameterForWebtransport $p_param)
    {
        $tmp  = $p_param->getTempBuff(['_quic', '_role']);
        $conn = $tmp['_quic']['conn'] ?? null;
        if($conn === null)
        {
            return null;
        }

        $ffi         = $this->ffi;
        $close_param = $p_param->getCloseParameter(false);

        // HTTP/3 正常終了コード: H3_NO_ERROR (0x0100)
        $code   = 0x0100;
        $reason = '';
        $len    = 0;

        if($close_param !== null)
        {
            if(isset($close_param['code']))
            {
                $code = (int)$close_param['code'];
            }
            if(isset($close_param['reason']) && is_string($close_param['reason']) && $close_param['reason'] !== '')
            {
                $reason = $close_param['reason'];
                // 送信バッファサイズおよびUDPペイロード上限を超えないよう安全に切り詰め
                $max_len = min((int)$this->send_framing_max_size, 1024);
                $len     = min(strlen($reason), $max_len);
                if($len > 0)
                {
                    FFI::memcpy($this->framing_send_buff, $reason, $len);
                }
            }
        }

        // quiche 0.30.1 直接呼び出し（const uint8_t *reason へ CData バッファを渡す）
        $ret = $ffi->quiche_conn_close(
            $conn,
            true,                       // application close
            $code,                      // error code (uint64_t)
            $this->framing_send_buff,   // const uint8_t *reason
            $len                        // size_t reason_len
        );

        // まだクローズフレームを送出可能な状態であれば送信パケットを抽出
        if($ret >= 0)
        {
            $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

            // 新たなタイムアウト時間をセットしてtickタイマをリセット
            $tmp['_quic']['tick_timeout'] = $ffi->quiche_conn_timeout_as_millis($conn);
            $p_param->setTempBuff($tmp);
            $p_param->resetTimer('tick');
        }

        return null;
    }
}
