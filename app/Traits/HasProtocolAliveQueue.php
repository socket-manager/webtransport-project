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
 * プロトコルUNIT（ALIVEキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 */
trait HasProtocolAliveQueue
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

    /**
     * QUIC切断情報のログ出力と緊急終了
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    abstract private function shutdownClosedQuic(ParameterForWebtransport $p_param): void;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * 生存確認（QUIC PINGフレーム送出）処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function aliveStart(ParameterForWebtransport $p_param): ?string
    {
        $tmp  = $p_param->getTempBuff(['_quic', '_role']);
        $conn = $tmp['_quic']['conn'] ?? null;

        $ffi = $this->ffi;

        if($conn === null)
        {
            $p_param->emergencyShutdown();
        }
        if($ffi->quiche_conn_is_closed($conn))
        {
            $this->shutdownClosedQuic($p_param);
        }

        // ハンドシェイク確立済みのコネクションに対してのみ PING（ACK誘発フレーム）を送出
        if($ffi->quiche_conn_is_established($conn))
        {
            $ret = $ffi->quiche_conn_send_ack_eliciting($conn);
            if($ret >= 0)
            {
                $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);
            }
        }

        return null;
    }
}
