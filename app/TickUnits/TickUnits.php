<?php
/**
 * ステータスUNIT登録クラスのファイル
 * 
 * モジュール管理クラスのsetTickUnitsメソッドへ引き渡されるクラスのファイル
 */
namespace App\TickUnits;

use RuntimeException;
use Closure;
use SplQueue;
use FFI;
use App\FfiLibrary\FfiQuiche;
use App\UnitParameter\ParameterForWebtransport;


/**
 * TICK UNIT登録クラス
 * 
 */
class TickUnits
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var FFI $ffi FFIインスタンス
     */
    private FFI $ffi;

    /**
     * @var Closure $resolve_quic_send_packet 送信パケット抽出コールバック
     */
    private Closure $resolve_quic_send_packet;

    // --- アロケーションフリーQUIC切断情報用バッファ ---
    //- 利用関数
    //- quiche_conn_local_error, quiche_conn_peer_error

    // アプリケーション層（WebTransport/HTTP3等）要因か低レイヤ（QUIC）要因かどうかのフラグ
    private mixed $close_error_is_app;
    // 切断理由コード
    private mixed $close_error_code;
    // 切断理由句
    private mixed $close_error_reason;
    // 切断理由句レングス
    private mixed $close_error_reason_len;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     * @param FfiQuiche $p_ffi_quiche FFIライブラリインスタンス
     */
    public function __construct(FfiQuiche $p_ffi_quiche)
    {
        $this->ffi = $p_ffi_quiche->getFfi();
        $this->resolve_quic_send_packet = $p_ffi_quiche->getResolveQuicSendPacketCallback();

        // --- アロケーションフリーQUIC切断情報用バッファ ---

        // アプリケーション層（WebTransport/HTTP3等）要因か低レイヤ（QUIC）要因かどうかのフラグ
        $this->close_error_is_app = $this->ffi->new("bool", false);
        if($this->close_error_is_app === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error is_app memory.");
        }
        // 切断理由コード
        $this->close_error_code = $this->ffi->new("uint64_t", false);
        if($this->close_error_code === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error code memory.");
        }
        // 切断理由句
        $this->close_error_reason = $this->ffi->new("const uint8_t *", false);
        if($this->close_error_reason === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error reason memory.");
        }
        // 切断理由句レングス
        $this->close_error_reason_len = $this->ffi->new("size_t", false);
        if($this->close_error_reason_len === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error reason_len memory.");
        }
    }

    /**
     * UNITリストを取得
     * 
     * @return array UNITリスト
     */
    public function getUnitList(): array
    {
        $ret = [];
        $ret[] = [
            'status' => TickStatusEnum::START->value,
            'unit' => $this->startPrepare(...)
        ];
        $ret[] = [
            'status' => TickStatusEnum::SEND_PREPARE->value,
            'unit' => $this->sendPrepare(...)
        ];
        $ret[] = [
            'status' => TickStatusEnum::SEND_FLUSH->value,
            'unit' => $this->sendFlush(...)
        ];
        return $ret;
    }

    /**
     * 開始準備ステータス
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名
     */
    private function startPrepare(ParameterForWebtransport $p_param): ?string
    {
        $tmp = $p_param->getTempBuff(['_quic']);
        if($tmp === null)
        {
            return $p_param->getStatusName();
        }
        if(($tmp['_quic']['conn'] ?? null) === null)
        {
            return $p_param->getStatusName();
        }
        return TickStatusEnum::SEND_PREPARE->value;
    }

    /**
     * 送信準備ステータス
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名
     */
    private function sendPrepare(ParameterForWebtransport $p_param): ?string
    {
        // QUICディスクリプタ取得
        $tmp  = $p_param->getTempBuff(['_quic', '_role']);
        $conn = $tmp['_quic']['conn'];

        $tick_timeout = $tmp['_quic']['tick_timeout'];
        if($p_param->elapsed('tick') <= $tick_timeout)
        {
            return $p_param->getStatusName();
        }

        $ffi = $this->ffi;

        // --- 1. QUIC内部タイマー進行（FFI直接メソッド呼び出し） ---
        $ffi->quiche_conn_on_timeout($conn);
        if($ffi->quiche_conn_is_closed($conn))
        {
            $this->shutdownClosedQuic($p_param);
        }

        // 新たなタイムアウト時間をセットしてtickタイマをリセット
        $tmp['_quic']['tick_timeout'] = $ffi->quiche_conn_timeout_as_millis($conn);
        $p_param->setTempBuff($tmp);
        $p_param->resetTimer('tick');

        // 送信データ抽出
        $executor = $this->resolve_quic_send_packet;
        $executor($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        $p_param->throwBreak();
    }

    /**
     * 送出ステータス
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名
     */
    private function sendFlush(ParameterForWebtransport $p_param): ?string
    {
        $tmp = $p_param->getTempBuff(['_quic']);

        /** @var SplQueue $tx_queue */
        $tx_queue = $tmp['_quic']['tx_queue'];

        while(!$tx_queue->isEmpty())
        {
            // 先頭要素の参照（破壊的 dequeue はまだしない）
            $item = $tx_queue->bottom();
            $data = $item['data'];

            // UDP/QUICのパラダイムでは、常にパケットの先頭（0バイト目）から丸ごと送信を試みる
            $sent = $p_param->protocol()->sendto($data);

            // エラー、または要求サイズ未満（部分送信）が発生した場合は「一滴も送れなかった」と判定
            if($sent === null || $sent < $item['size'])
            {
                // ソケットの送信バッファが一時的に満杯（EAGAIN）とみなし、
                // キューの先頭にパケットを完全に無傷のまま残した状態で、同じステータスに居座る
                $p_param->setTempBuff($tmp);
                return $p_param->getStatusName();
            }
            else
            {
                // 要求サイズ通り、完璧に1パケット丸ごと送出できた場合のみ、キューから完全破壊抽出
                $tx_queue->dequeue();
            }
        }

        $p_param->setTempBuff($tmp);
        return TickStatusEnum::SEND_PREPARE->value;
    }

    /**
     * QUIC切断情報のログ出力と緊急終了
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    private function shutdownClosedQuic(ParameterForWebtransport $p_param): void
    {
        $tmp  = $p_param->getTempBuff(['_quic']);
        $conn = $tmp['_quic']['conn'];
        $ffi  = $this->ffi;

        // local / peer の切断情報をそれぞれ取得
        foreach(['local', 'peer'] as $type)
        {
            // 共通のピン留め領域を再利用
            if($type === 'local')
            {
                $ret = $ffi->quiche_conn_local_error(
                    $conn,
                    FFI::addr($this->close_error_is_app),
                    FFI::addr($this->close_error_code),
                    FFI::addr($this->close_error_reason),
                    FFI::addr($this->close_error_reason_len)
                );
            }
            else
            {
                $ret = $ffi->quiche_conn_peer_error(
                    $conn,
                    FFI::addr($this->close_error_is_app),
                    FFI::addr($this->close_error_code),
                    FFI::addr($this->close_error_reason),
                    FFI::addr($this->close_error_reason_len)
                );
            }

            // 切断情報が存在しない場合はスキップ
            if(!$ret)
            {
                continue;
            }

            // 切断情報を取得
            $is_app = (bool)$this->close_error_is_app->cdata;
            $code   = (int)$this->close_error_code->cdata;
            $len    = (int)$this->close_error_reason_len->cdata;

            $reason = '';
            if($len > 0 && !FFI::isNull($this->close_error_reason))
            {
                $reason = FFI::string(
                    $ffi->cast('char *', $this->close_error_reason),
                    $len
                );
            }

            // 切断情報をログ出力
            $p_param->logWriter('error', [
                'quic_close_source' => $type,
                'is_app'            => $is_app,
                'code'              => $code,
                'reason'            => $reason
            ]);
        }

        // 緊急終了（内部で例外発生）
        $p_param->emergencyShutdown();
    }
}
