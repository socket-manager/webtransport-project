<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use FFI;
use RuntimeException;
use App\Enums\Role;
use App\FfiLibrary\FfiQuiche;
use App\UnitParameter\ParameterForWebtransport;


/**
 * quicheのC関数ポインタおよび送受信データ領域を起動時に1座固定（ピン留め）するTrait
 */
trait HasQuicheDatasPinned
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    // --- アロケーションフリー FFI インスタンス ---

    private FFI $ffi;

    // --- アロケーションフリー quiche_config データ領域 ---
    //- 利用関数
    //- quiche_accept, quche_connect
    private mixed $config;

    // --- アロケーションフリー h3_config データ領域 ---
    //- 利用関数
    //- quiche_h3_conn_new_with_transport
    private mixed $h3_config;

    // --- アロケーションフリー鍵ホスト名領域 ---
    //- 利用関数
    //- quiche_connect, quiche_h3_send_request
    private mixed $authority;

    // --- アロケーションフリーpathヘッダ領域 ---
    //- 利用関数
    //- quiche_connect
    private mixed $path_header;

    // --- アロケーションフリーアドレス情報（local）用永続データ領域 ---
    //- 利用関数
    //- quiche_accept, quiche_connect
    private mixed $local_addr_reusable;

    // --- アロケーションフリーアドレス情報（peer）用永続データ領域 ---
    //- 利用関数
    //- quiche_accept, quiche_connect
    private mixed $peer_addr_reusable;

    // --- アロケーションフリー受信用永続データ領域 ---
    //- 利用関数
    //- quiche_accept, quiche_connect, quiche_conn_recv
    private mixed $recv_addr_reusable;
    private mixed $recv_local_sockaddr_in;
    private mixed $recv_remote_sockaddr_in;

    // --- アロケーションフリーパケットバッファサイズ ---
    private mixed $packet_buff_size;

    // --- アロケーションフリーパケットバッファ ---
    //- 利用関数
    //- quiche_conn_send, quiche_conn_recv, quiche_h3_conn_dgram_recv
    private mixed $packet_buff;

    // --- アロケーションフリーフレーミングサイズ（送信用） ---
    private mixed $send_framing_max_size;

    // --- アロケーションフリーフレーミング送信バッファ ---
    //- 利用関数
    //- quiche_h3_send_body, quiche_h3_dgram_write, quiche_conn_close
    private mixed $framing_send_buff;

    // --- アロケーションフリーフレーミングサイズ（受信用） ---
    private mixed $recv_framing_max_size;

    // --- アロケーションフリーフレーミング受信バッファ ---
    //- 利用関数
    //- quiche_h3_recv_body
    private mixed $framing_recv_buff;

    // --- アロケーションフリーHTTP/3イベント受け取り用ポインタバッファ ---
    //- 利用関数
    //- quiche_h3_conn_poll
    private mixed $h3_event_ptr_reusable;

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
     * サーバー起動時（初期化フェーズ）にすべてのquiche永続領域を1座固定（ピン留め）する
     * 
     * @param FfiQuiche $p_ffi_library FFIライブラリ
     * @param array $p_ffi_conf ffi_library.phpの設定値
     * @param array $p_const_conf 定数設定値
     * @param Role $p_role ロール（SERVER or CLIENT）
     */
    protected function initializeQuicheDatas(FfiQuiche $p_ffi_library, array $p_ffi_conf, array $p_const_conf, Role $p_role): void
    {
        // FFIインスタンスを取得
        $p_ffi = $p_ffi_library->getFfi();
        $this->ffi = $p_ffi;

        // quiche_config の取得
        $this->config = $p_ffi_library->initializeFrameworkQuicConfig($p_ffi_conf['quiche_config'], $p_role);

        // h3_config の取得
        $this->h3_config = $p_ffi_library->createWebTransportH3Config($p_ffi_conf['h3_config']);

        // --- アロケーションフリー鍵ホスト名領域 ---

        $this->authority = $p_const_conf['authority'];

        // --- アロケーションフリーpathヘッダ領域 ---

        $this->path_header = $p_const_conf['path_header'];

        // --- アロケーションフリーアドレス情報（local）用永続データ領域 ---

        $this->local_addr_reusable = $p_ffi->new("struct sockaddr_in", false);
        if($this->local_addr_reusable === null)
        {
            throw new RuntimeException("Failed to allocate reusable local sockaddr_in memory.");
        }

        // localのファミリをあらかじめ IPv4(2) に1座固定
        $this->local_addr_reusable->sin_family  = 2;

        // --- アロケーションフリーアドレス情報（peer）用永続データ領域 ---

        $this->peer_addr_reusable = $p_ffi->new("struct sockaddr_in", false);
        if($this->peer_addr_reusable === null)
        {
            throw new RuntimeException("Failed to allocate reusable peer sockaddr_in memory.");
        }

        // peerのファミリをあらかじめ IPv4(2) に1座固定
        $this->peer_addr_reusable->sin_family  = 2;

        // --- アロケーションフリー受信用永続データ領域 ---

        // メタ情報構造体、ローカル用、リモート用のIPv4具象構造体をすべてアンマネージド（false）で永続確保
        $this->recv_addr_reusable      = $p_ffi->new("quiche_recv_info", false);
        $this->recv_local_sockaddr_in  = $p_ffi->new("struct sockaddr_in", false);
        $this->recv_remote_sockaddr_in = $p_ffi->new("struct sockaddr_in", false);

        if($this->recv_addr_reusable === null
        || $this->recv_local_sockaddr_in === null
        || $this->recv_remote_sockaddr_in === null)
        {
            throw new RuntimeException("Failed to allocate reusable sockaddr memory.");
        }

        // 起動時にあらかじめ、ガワ（sockaddr*）に対して具象（sockaddr_in）のポインタを紐付け固定しておく
        $this->recv_addr_reusable->to   = $p_ffi->cast("struct sockaddr *", FFI::addr($this->recv_local_sockaddr_in));
        $this->recv_addr_reusable->from = $p_ffi->cast("struct sockaddr *", FFI::addr($this->recv_remote_sockaddr_in));
        
        // 受信先・受信元のファミリをあらかじめ IPv4(2) に1座固定
        $this->recv_local_sockaddr_in->sin_family  = 2;
        $this->recv_remote_sockaddr_in->sin_family = 2;

        // 構造体サイズを固定値で1座固定。通常は16バイト固定
        $this->recv_addr_reusable->to_len   = FFI::sizeof($p_ffi->type("struct sockaddr_in"));
        $this->recv_addr_reusable->from_len = FFI::sizeof($p_ffi->type("struct sockaddr_in"));

        // --- アロケーションフリーパケットバッファサイズ ---

        $this->packet_buff_size = $p_const_conf['packet_buff_size'];

        // --- アロケーションフリーパケットバッファ ---

        $this->packet_buff = $p_ffi->new("uint8_t[{$p_const_conf['packet_buff_size']}]", false);
        if($this->packet_buff === null)
        {
            throw new RuntimeException("Failed to allocate reusable packet_buff memory.");
        }

        // --- アロケーションフリーフレーミングサイズ（送信用） ---

        $this->send_framing_max_size = $p_const_conf['framing_max_size']['send'];

        // --- アロケーションフリーフレーミング送信バッファ ---

        $this->framing_send_buff = $p_ffi->new("uint8_t[{$p_const_conf['framing_max_size']['send']}]", false);
        if($this->framing_send_buff === null)
        {
            throw new RuntimeException("Failed to allocate reusable framing_send_buff memory.");
        }

        // --- アロケーションフリーフレーミングサイズ（受信用） ---

        $this->recv_framing_max_size = $p_const_conf['framing_max_size']['recv'];

        // --- アロケーションフリーフレーミング受信バッファ ---

        $this->framing_recv_buff = $p_ffi->new("uint8_t[{$p_const_conf['framing_max_size']['recv']}]", false);
        if($this->framing_recv_buff === null)
        {
            throw new RuntimeException("Failed to allocate reusable framing_recv_buff memory.");
        }

        // --- アロケーションフリーHTTP/3イベント受け取り用ポインタバッファ ---

        // 「quiche_h3_event構造体へのポインタ」を格納するための領域（*）を、アンマネージド(false)で1座固定確保
        $this->h3_event_ptr_reusable = $p_ffi->new("quiche_h3_event *", false);
        if($this->h3_event_ptr_reusable === null)
        {
            throw new RuntimeException("Failed to allocate reusable h3 event pointer bucket.");
        }

        // --- アロケーションフリーQUIC切断情報用バッファ ---

        // アプリケーション層（WebTransport/HTTP3等）要因か低レイヤ（QUIC）要因かどうかのフラグ
        $this->close_error_is_app = $p_ffi->new("bool", false);
        if($this->close_error_is_app === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error is_app memory.");
        }
        // 切断理由コード
        $this->close_error_code = $p_ffi->new("uint64_t", false);
        if($this->close_error_code === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error code memory.");
        }
        // 切断理由句
        $this->close_error_reason = $p_ffi->new("const uint8_t *", false);
        if($this->close_error_reason === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error reason memory.");
        }
        // 切断理由句レングス
        $this->close_error_reason_len = $p_ffi->new("size_t", false);
        if($this->close_error_reason_len === null)
        {
            throw new RuntimeException("Failed to allocate reusable close error reason_len memory.");
        }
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
