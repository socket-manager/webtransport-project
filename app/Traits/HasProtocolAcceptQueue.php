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
use App\Enums\WebtransportCloseCode;
use App\ProtocolUnits\H3Event;
use App\ProtocolUnits\ProtocolForWebtransportStatusEnum;
use App\UnitParameter\ParameterForWebtransport;


/**
 * プロトコルUNIT（ACCEPTキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 * @property int $cid_length CIDレングス
 * @property mixed $config quiche用Configインスタンス
 * @property mixed $h3_config quiche用H3Configインスタンス
 * @property mixed $local_addr_reusable アロケーションフリーアドレス情報（local）用永続データ領域
 * @property mixed $peer_addr_reusable アロケーションフリーアドレス情報（peer）用永続データ領域
 * @property mixed $recv_addr_reusable アロケーションフリー受信用永続データ領域
 * @property mixed $recv_local_sockaddr_in アロケーションフリー受信先sockaddr_in領域
 * @property mixed $recv_remote_sockaddr_in アロケーションフリー受信元sockaddr_in領域
 * @property mixed $packet_buff アロケーションフリーパケットバッファ
 * @property mixed $h3_event_ptr_reusable アロケーションフリーHTTP/3イベント受け取り用ポインタバッファ
 */
trait HasProtocolAcceptQueue
{
    //--------------------------------------------------------------------------
    // プロトタイプ宣言
    //--------------------------------------------------------------------------

    /**
     * エンディアン対応済みのポート番号を返す
     * 
     * @param int $p_port ポート番号
     * @return int 変換後のポート番号
     */
    abstract private function htons(int $p_port): int;

    /**
     * エンディアン対応済みのIPアドレスを返す
     * 
     * @param string $p_ip IPアドレス
     * @return int 変換後のIPアドレス
     */
    abstract private function inet_addr(string $p_ip): int;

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
     * initialパケットの受信と応答
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function acceptRecvPrepareInitial(ParameterForWebtransport $p_param): ?string
    {
        // データ受信
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::ACCEPT_INITIAL_UDP_RECV_FAILED->toCloseParameter(), false);
        }
        if($bytes === null)
        {
            return $p_param->getStatusName();
        }

        $tmp = $p_param->getTempBuff(['_quic']);

        // ディスクリプタの user_property を改めて初期化
        $tmp = [
            '_role' => Role::SERVER,
            '_quic' => [
                'conn'              => null,
                'h3_conn'           => null,
                'tx_queue'          => new SplQueue(),
                'dcid'              => $tmp['_quic']['dcid'],   // すでにキー取得コールバックで設定済み
                'scid'              => $tmp['_quic']['scid'],   // 同上
                'tick_timeout'      => null,    // TICKキューでのタイムアウト
            ],
            '_streams' => [],
            '_streams_names' => [],
            '_datagram' => [
                'recv_buf' => '',
            ],
            '_webtransport' => [
                'capsule_stream_id' => null,    // Capsule 用ストリーム
                'ready' => false,               // ACCEPT 完了フラグ
                'headers' => [],
            ],
            '_cid_table' => [],  // CIDローテーションテーブル
            '_next_stream_id' => [
                'bidi' => 1,
                'uni'  => 19,
            ],
        ];

        $ffi = $this->ffi;

        $dcid_bin = hex2bin($tmp['_quic']['dcid']);
        $scid_bin = random_bytes($this->cid_length);
        $dcid_len = strlen($dcid_bin);
        $scid_len = strlen($scid_bin);

        // CData バッファへ CID を複製（const uint8_t * への PHP string 直渡し禁止規約準拠）
        $scid_buf = $ffi->new("uint8_t[{$scid_len}]");
        FFI::memcpy($scid_buf, $scid_bin, $scid_len);
        $dcid_buf = $ffi->new("uint8_t[{$dcid_len}]");
        FFI::memcpy($dcid_buf, $dcid_bin, $dcid_len);

        // アドレス取得
        $local_host  = '';
        $local_port  = -1;
        $p_param->getLocalAddr($local_host, $local_port);

        $local_in = $this->local_addr_reusable;
        $peer_in  = $this->peer_addr_reusable;

        // ローカルとリモートの sockaddr_in 構造体へ値を設定
        $local_in->sin_port = $this->htons($local_port);
        $local_in->sin_addr->s_addr = $this->inet_addr($local_host);
        $peer_in->sin_port = $this->htons($remote_port);
        $peer_in->sin_addr->s_addr = $this->inet_addr($remote_host);

        // IPv4 sockaddr_in 構造体の物理サイズ
        $sockaddr_len = FFI::sizeof($ffi->type("struct sockaddr_in"));

        // コネクションオブジェクトの生成
        $conn = $ffi->quiche_accept(
            $scid_buf,                                                  // 1. サーバーが生成したSCID
            $scid_len,                                                  // 2. SCIDの長さ
            null,                                                       // 3. クライアントが最初に送ってきたDCID (Original DCID)
            0,                                                          // 4. ODCIDの長さ
            $ffi->cast("struct sockaddr *", FFI::addr($local_in)),      // 5. ローカルアドレス構造体
            $sockaddr_len,                                              // 6. 構造体のサイズ
            $ffi->cast("struct sockaddr *", FFI::addr($peer_in)),       // 7. リモートアドレス構造体
            $sockaddr_len,                                              // 8. 構造体のサイズ
            $this->config                                               // 9. quiche設定オブジェクト
        );

        // セグフォガード: 接続生成に失敗した場合は即座に遮断（最強のDoS盾）
        if($conn === null || FFI::isNull($conn))
        {
            $p_param->emergencyShutdown();
        }

        $tmp['_quic']['conn'] = $conn;
        $tmp['_quic']['scid'] = bin2hex($scid_bin);

        $tmp['_quic']['tick_timeout'] = $ffi->quiche_conn_timeout_as_millis($conn);
        $p_param->resetTimer('tick');           // 初回TICKキュー用のタイマ開始

        $p_param->setTempBuff($tmp);

        // 受信用アドレス情報のセット
        $this->recv_local_sockaddr_in->sin_port = $this->htons($local_port);
        $this->recv_local_sockaddr_in->sin_addr->s_addr = $this->inet_addr($local_host);
        $this->recv_remote_sockaddr_in->sin_port = $this->htons($remote_port);
        $this->recv_remote_sockaddr_in->sin_addr->s_addr = $this->inet_addr($remote_host);

        // 受信取り込み
        FFI::memcpy($this->packet_buff, $data, $bytes);
        $rc = $ffi->quiche_conn_recv(
            $conn,
            $this->packet_buff,
            $bytes,
            FFI::addr($this->recv_addr_reusable)
        );

        if($rc < 0 && $rc !== -1) // -1 は QUICHE_ERR_DONE (正常)
        {
            // 深刻な受信エラー
            $p_param->close(WebtransportCloseCode::ACCEPT_INITIAL_QUIC_RECV_FAILED->toCloseParameter(), false);
        }

        // QUIC が送信すべきデータの抽出
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        return ProtocolForWebtransportStatusEnum::WAIT_ESTABLISHED_CHECK->value;
    }

    /**
     * データ受信待ちとestablished判定
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function acceptWaitEstablishedCheck(ParameterForWebtransport $p_param): ?string
    {
        // データ受信
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::ACCEPT_HANDSHAKE_UDP_RECV_FAILED->toCloseParameter(), false);
        }
        if($bytes === null)
        {
            return $p_param->getStatusName();
        }

        // QUIC / アドレス情報 / Role の一時領域取得
        $tmp = $p_param->getTempBuff(['_quic', '_role']);

        $conn = $tmp['_quic']['conn'];
        $ffi  = $this->ffi;

        // 受信用アドレス情報のセット
        $local_host = '';
        $local_port = -1;
        $p_param->getLocalAddr($local_host, $local_port);
        $this->recv_local_sockaddr_in->sin_port = $this->htons($local_port);
        $this->recv_local_sockaddr_in->sin_addr->s_addr = $this->inet_addr($local_host);
        $this->recv_remote_sockaddr_in->sin_port = $this->htons($remote_port);
        $this->recv_remote_sockaddr_in->sin_addr->s_addr = $this->inet_addr($remote_host);

        // 受信取り込み
        FFI::memcpy($this->packet_buff, $data, $bytes);
        $rc = $ffi->quiche_conn_recv(
            $conn,
            $this->packet_buff,
            $bytes,
            FFI::addr($this->recv_addr_reusable)
        );

        if($rc < 0 && $rc !== -1) // -1 は QUICHE_ERR_DONE (正常)
        {
            // 深刻な受信エラー
            $p_param->close(WebtransportCloseCode::ACCEPT_HANDSHAKE_QUIC_RECV_FAILED->toCloseParameter(), false);
        }

        // 相手からの切断
        if($ffi->quiche_conn_is_closed($conn))
        {
            $this->shutdownClosedQuic($p_param);
        }

        // QUIC ハンドシェイク完了判定
        $established = $ffi->quiche_conn_is_established($conn);
        if(!$established)
        {
            // まだハンドシェイク中 → 応答パケットがあれば抽出して現在のステータスに居座る
            $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);
            return $p_param->getStatusName();
        }

        // ハンドシェイク完了 → HTTP/3 セッション初期化
        $h3_conn = $ffi->quiche_h3_conn_new_with_transport($conn, $this->h3_config);
        if($h3_conn === null || FFI::isNull($h3_conn))
        {
            // HTTP/3 初期化失敗 → この接続のみ切断
            $p_param->close(WebtransportCloseCode::ACCEPT_H3_INIT_FAILED->toCloseParameter(), false);
        }
        $tmp['_quic']['h3_conn'] = $h3_conn;

        // ディスクリプタ領域へ保存
        $p_param->setTempBuff($tmp);

        // 送信データ抽出とCIDマイグレーション（SETTINGSフレーム等の送信）
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        return ProtocolForWebtransportStatusEnum::WAIT_CONNECT->value;
    }

    /**
     * ポーリングしながらH3_EVENT_HEADERSイベントが来るのを待ってレスポンス送信
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function acceptWaitConnect(ParameterForWebtransport $p_param): ?string
    {
        $tmp = $p_param->getTempBuff(['_quic', '_role', '_webtransport']);
        $conn    = $tmp['_quic']['conn'];
        $h3_conn = $tmp['_quic']['h3_conn'];
        $ffi     = $this->ffi;

        // 1-RTT パケット（SETTINGS や CONNECT HEADERS を含む UDP パケット）の受信取り込み
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::ACCEPT_CONNECT_UDP_RECV_FAILED->toCloseParameter(), false);
        }

        if($bytes !== null)
        {
            $local_host = '';
            $local_port = -1;
            $p_param->getLocalAddr($local_host, $local_port);
            $this->recv_local_sockaddr_in->sin_port = $this->htons($local_port);
            $this->recv_local_sockaddr_in->sin_addr->s_addr = $this->inet_addr($local_host);
            $this->recv_remote_sockaddr_in->sin_port = $this->htons($remote_port);
            $this->recv_remote_sockaddr_in->sin_addr->s_addr = $this->inet_addr($remote_host);
            FFI::memcpy($this->packet_buff, $data, $bytes);
            $rc = $ffi->quiche_conn_recv(
                $conn,
                $this->packet_buff,
                $bytes,
                FFI::addr($this->recv_addr_reusable)
            );
            if($rc < 0 && $rc !== -1)
            {
                $p_param->close(WebtransportCloseCode::ACCEPT_CONNECT_QUIC_RECV_FAILED->toCloseParameter(), false);
            }
            if($ffi->quiche_conn_is_closed($conn))
            {
                $this->shutdownClosedQuic($p_param);
            }
        }

        $is_connected = false;
        $stream_id = null;
        while(true)
        {
            $stream_id = $ffi->quiche_h3_conn_poll($h3_conn, $conn, FFI::addr($this->h3_event_ptr_reusable));
            if($stream_id < 0)
            {
                break; // これ以上処理すべきH3イベントなし
            }

            // 起動時固定バッファにC言語側から書き込まれたイベントポインタを取り出し
            $ev_object = $this->h3_event_ptr_reusable;
            try
            {
                $ev_type = $ffi->quiche_h3_event_type($ev_object);

                // --- リクエストヘッダを受信 ---
                if($ev_type === H3Event::HEADERS->value)
                {
                    $headers = [];
                    $ffi->quiche_h3_event_for_each_header(
                        $ev_object,
                        function ($name, $name_len, $value, $value_len, $argp) use ($ffi, &$headers): int
                        {
                            $k = strtolower(FFI::string($name, $name_len));
                            $v = FFI::string($value, $value_len);
                            if(isset($headers[$k]))
                            {
                                // すでに存在する場合はカンマで結合（RFC 9110 仕様）
                                $headers[$k] .= ', ' . $v;
                            }
                            else
                            {
                                $headers[$k] = $v;
                            }
                            return 0;
                        },
                        null
                    );

                    // Extended CONNECT (WebTransport) 要求の検証
                    if(isset($headers[':method'], $headers[':protocol'])
                    && $headers[':method'] === 'CONNECT'
                    && strtolower($headers[':protocol']) === 'webtransport')
                    {
                        // HTTP/3 CONNECT 用の Cの構造体配列ヘッダを生成
                        $php_headers = [
                            [':status', '200'],
                            ['sec-webtransport-http3-draft', 'draft02'],
                        ];
                        $header_count = count($php_headers);

                        // メソッド内一時確保（PHP GC管理による自動解放）
                        $c_headers = $ffi->new("quiche_h3_header[{$header_count}]");
                        $pinned_buffers = [];
                        foreach($php_headers as $i => $h)
                        {
                            $name_len  = strlen($h[0]);
                            $value_len = strlen($h[1]);
                            $name_buf = $ffi->new("uint8_t[{$name_len}]");
                            FFI::memcpy($name_buf, $h[0], $name_len);
                            $value_buf = $ffi->new("uint8_t[{$value_len}]");
                            FFI::memcpy($value_buf, $h[1], $value_len);

                            // 関数を抜けるまでPHPのGCに回収されないようピン留め
                            $pinned_buffers[] = $name_buf;
                            $pinned_buffers[] = $value_buf;
                            $c_headers[$i]->name      = $ffi->cast("const uint8_t *", FFI::addr($name_buf));
                            $c_headers[$i]->name_len  = $name_len;
                            $c_headers[$i]->value     = $ffi->cast("const uint8_t *", FFI::addr($value_buf));
                            $c_headers[$i]->value_len = $value_len;
                        }

                        // HTTP/3 CONNECT レスポンス送信
                        $rc = $ffi->quiche_h3_send_response(
                            $h3_conn,
                            $conn,
                            $stream_id,
                            $c_headers,
                            $header_count,
                            false
                        );
                        if($rc < 0)
                        {
                            $p_param->close(WebtransportCloseCode::ACCEPT_H3_RESPONSE_SEND_FAILED->toCloseParameter(), false);
                        }

                        // 受信ヘッダの永続化
                        $tmp['_webtransport']['headers'] = $headers;

                        // CONNECT 成功 → フラグを立ててループを抜ける
                        $is_connected = true;

                        break;
                    }

                    // WebTransport CONNECT 以外のリクエスト：DoS盾思想に基づき、即座に接続遮断
                    $p_param->close(WebtransportCloseCode::ACCEPT_INVALID_CONNECT_REQUEST->toCloseParameter(), false);
                }

                // --- ストリーム終了（CONNECT 完了前に FIN が来た場合） ---
                if($ev_type === H3Event::FINISHED->value)
                {
                    $p_param->close(WebtransportCloseCode::ACCEPT_PREMATURE_CONNECT_FIN->toCloseParameter(), false);
                }
                // H3Event::DATA など CONNECT 完了前のその他イベントは読み飛ばし（finally で解放）
            }
            finally
            {
                // どの分岐を通過・脱出しても確実に単一解放する
                $ffi->quiche_h3_event_free($ev_object);
            }
        }

        // QUIC が送信すべきデータがあるか確認（ACKやCONNECT 200応答など）と送信処理
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        // CONNECT 成功時のステータス移行
        if($is_connected)
        {
            // CONNECT 成功 → WebTransport セッション ready
            $tmp['_webtransport']['ready'] = true;

            // Capsule 用ストリームID を保存
            $tmp['_webtransport']['capsule_stream_id'] = $stream_id;
            $p_param->setTempBuff($tmp);
            $this->accepted($p_param);
            return null; // ステータス完了。次の常駐メインループ（通信可能フェーズ）へ引き継ぐ
        }

        // CONNECT 要求がまだ届いていない場合は現在のステータスを維持してポーリング継続
        return $p_param->getStatusName();
    }

    /**
     * アクセプト完了時の処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    protected function accepted(ParameterForWebtransport $p_param)
    {
        return;
    }
}
