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
 * プロトコルUNIT（CONNECTキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 * @property int $cid_length CIDレングス
 * @property mixed $config quiche用Configインスタンス
 * @property mixed $h3_config quiche用H3Configインスタンス
 * @property mixed $local_addr_reusable アロケーションフリーアドレス情報（local）用永続データ領域
 * @property mixed $peer_addr_reusable アロケーションフリーアドレス情報（peer）用永続データ領域
 * @property mixed $authority アロケーションフリー鍵ホスト名領域
 * @property mixed $path_header アロケーションフリーpathヘッダ領域
 * @property mixed $recv_addr_reusable アロケーションフリー受信用永続データ領域
 * @property mixed $recv_local_sockaddr_in アロケーションフリー受信先sockaddr_in領域
 * @property mixed $recv_remote_sockaddr_in アロケーションフリー受信元sockaddr_in領域
 * @property mixed $packet_buff アロケーションフリーパケットバッファ
 * @property mixed $h3_event_ptr_reusable アロケーションフリーHTTP/3イベント受け取り用ポインタバッファ
 */
trait HasProtocolConnectQueue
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
     * Initialパケット送信準備
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function connectSendPrepareInitial(ParameterForWebtransport $p_param): ?string
    {
        // ディスクリプタの user_property を初期化
        $tmp = [
            '_role' => Role::CLIENT,
            '_quic' => [
                'conn'              => null,
                'h3_conn'           => null,
                'tx_queue'          => new SplQueue(),
                'dcid'              => null,
                'scid'              => null,
                'tick_timeout'      => null,
            ],
            '_streams' => [],
            '_streams_names' => [],
            '_datagram' => [
                'recv_buf' => '',
            ],
            '_webtransport' => [
                'capsule_stream_id' => null,  // Capsule 用ストリーム
                'ready' => false,             // CONNECT 完了フラグ
                'headers' => [],
            ],
            '_cid_table' => [],  // CIDローテーションテーブル
            '_next_stream_id' => [
                'bidi' => 4,
                'uni'  => 18,
            ],
        ];

        $ffi = $this->ffi;

        // セッションごとにユニークな SCID を生成
        $scid_bin = random_bytes($this->cid_length);
        $scid_len = strlen($scid_bin);

        // CData バッファへ SCID を複製（const uint8_t * への PHP string 直渡し禁止規約準拠）
        $scid_buf = $ffi->new("uint8_t[{$scid_len}]");
        FFI::memcpy($scid_buf, $scid_bin, $scid_len);

        // アドレス取得
        $local_host  = '';
        $local_port  = -1;
        $remote_host = '';
        $remote_port = -1;
        $p_param->getLocalAddr($local_host, $local_port);
        $p_param->getRemoteAddr($remote_host, $remote_port);

        $local_in = $this->local_addr_reusable;
        $peer_in  = $this->peer_addr_reusable;

        // ローカルとリモートの sockaddr_in 構造体へ値を設定
        $local_in->sin_port = $this->htons($local_port);
        $local_in->sin_addr->s_addr = $this->inet_addr($local_host);
        $peer_in->sin_port = $this->htons($remote_port);
        $peer_in->sin_addr->s_addr = $this->inet_addr($remote_host);

        // IPv4 sockaddr_in 構造体の物理サイズ
        $sockaddr_len = FFI::sizeof($local_in);

        // コネクションオブジェクトの生成
        $conn = $ffi->quiche_connect(
            $this->authority,                                           // 1. 接続先ホスト名 (const char *)
            $scid_buf,                                                  // 2. クライアントが生成したSCID (const uint8_t *)
            $scid_len,                                                  // 3. SCIDの長さ
            $ffi->cast("struct sockaddr *", FFI::addr($local_in)),      // 4. ローカルアドレス構造体
            $sockaddr_len,                                              // 5. 構造体のサイズ
            $ffi->cast("struct sockaddr *", FFI::addr($peer_in)),       // 6. リモートアドレス構造体
            $sockaddr_len,                                              // 7. 構造体のサイズ
            $this->config                                               // 8. quiche設定オブジェクト
        );

        if($conn === null || FFI::isNull($conn))
        {
            $p_param->emergencyShutdown();
        }

        $tmp['_quic']['conn'] = $conn;
        $tmp['_quic']['scid'] = bin2hex($scid_bin);

        $tmp['_quic']['tick_timeout'] = $ffi->quiche_conn_timeout_as_millis($conn);
        $p_param->resetTimer('tick');                 // 初回TICKキュー用のタイマ開始

        // 送信データ抽出とCIDマイグレーション
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        // 保存
        $p_param->setTempBuff($tmp);

        return ProtocolForWebtransportStatusEnum::WAIT_ESTABLISHED_CHECK->value;
    }

    /**
     * ハンドシェイク完了検知とHTTP/3 CONNECT リクエスト送信
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function connectWaitEstablishedCheck(ParameterForWebtransport $p_param): ?string
    {
        // データ受信
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::CONNECT_HANDSHAKE_UDP_RECV_FAILED->toCloseParameter(), false);
        }
        if($bytes === null)
        {
            return $p_param->getStatusName();
        }

        $tmp  = $p_param->getTempBuff(['_quic', '_webtransport', '_role']);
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
            $p_param->close(WebtransportCloseCode::CONNECT_HANDSHAKE_QUIC_RECV_FAILED->toCloseParameter(), false);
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
        if($tmp['_quic']['h3_conn'] === null)
        {
            $h3_conn = $ffi->quiche_h3_conn_new_with_transport($conn, $this->h3_config);
            if($h3_conn === null || FFI::isNull($h3_conn))
            {
                // HTTP/3 初期化失敗 → この接続のみ切断
                $p_param->close(WebtransportCloseCode::CONNECT_H3_INIT_FAILED->toCloseParameter(), false);
            }
            $tmp['_quic']['h3_conn'] = $h3_conn;
        }
        else
        {
            $h3_conn = $tmp['_quic']['h3_conn'];
        }

        // HTTP/3 CONNECT 用の Cの構造体配列ヘッダを生成
        $php_headers = [
            [":method", "CONNECT"],
            [":scheme", "https"],
            [":path", $this->path_header],
            // 通常は'/'  
            // ネームスペースとして利用できる。  
            [":authority", $this->authority],
            [":protocol", "webtransport"],
        ];
        $header_count = count($php_headers);

        // メソッド内一時確保（PHP GC管理による自動解放）
        $c_headers = $ffi->new("quiche_h3_header[{$header_count}]");

        // メモリ空間の永続化コンテナ（CDataポインタの生存期間をこの関数を抜けるまで保証する）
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

            // 構造体の各ポインタメンバへ代入
            $c_headers[$i]->name      = $ffi->cast("const uint8_t *", FFI::addr($name_buf));
            $c_headers[$i]->name_len  = $name_len;
            $c_headers[$i]->value     = $ffi->cast("const uint8_t *", FFI::addr($value_buf));
            $c_headers[$i]->value_len = $value_len;
        }

        // HTTP/3 CONNECT リクエスト送信
        $stream_id = $ffi->quiche_h3_send_request(
            $h3_conn,
            $conn,
            $c_headers,
            $header_count,
            false // fin=false（CONNECTなのでFINは送らない）
        );
        if($stream_id < 0)
        {
            // CONNECT リクエスト生成失敗
            $p_param->close(WebtransportCloseCode::CONNECT_REQUEST_SEND_FAILED->toCloseParameter(), false);
        }

        // Capsule 用ストリームID を保存
        $tmp['_webtransport']['capsule_stream_id'] = $stream_id;

        // ディスクリプタ領域へ保存
        $p_param->setTempBuff($tmp);

        // 送信データ抽出とCIDマイグレーション
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        // WebTransport Response を受信するステータスへ進む
        return ProtocolForWebtransportStatusEnum::WAIT_CONNECT_RESPONSE_RECV->value;
    }

    /**
     * HTTP/3 CONNECT レスポンスの受信判定
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function connectWaitConnectResponseRecv(ParameterForWebtransport $p_param): ?string
    {
        // データ受信
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::CONNECT_RESPONSE_UDP_RECV_FAILED->toCloseParameter(), false);
        }
        if($bytes === null)
        {
            return $p_param->getStatusName();
        }

        // QUIC / HTTP3 の一時領域取得
        $tmp = $p_param->getTempBuff(['_quic', '_webtransport', '_role']);

        $conn    = $tmp['_quic']['conn'];
        $h3_conn = $tmp['_quic']['h3_conn'];
        $ffi     = $this->ffi;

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
            $p_param->close(WebtransportCloseCode::CONNECT_RESPONSE_QUIC_RECV_FAILED->toCloseParameter(), false);
        }

        // 相手からの切断
        if($ffi->quiche_conn_is_closed($conn))
        {
            $this->shutdownClosedQuic($p_param);
        }

        $is_connected = false;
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

                // --- CONNECT 応答ヘッダ ---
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

                    // CONNECT のステータスコードを確認
                    if(isset($headers[':status']) && (int)$headers[':status'] === 200)
                    {
                        // 受信ヘッダの永続化
                        $tmp['_webtransport']['headers'] = $headers;
                        // CONNECT 成功 → フラグを立ててループを抜ける
                        $is_connected = true;
                        break;
                    }

                    // CONNECT 失敗
                    $p_param->close(WebtransportCloseCode::CONNECT_RESPONSE_REJECTED->toCloseParameter(), false);
                }

                // --- ストリーム終了（CONNECT 完了前に FIN が来た場合） ---
                if($ev_type === H3Event::FINISHED->value)
                {
                    $p_param->close(WebtransportCloseCode::CONNECT_PREMATURE_RESPONSE_FIN->toCloseParameter(), false);
                }
                // H3Event::DATA など CONNECT 完了前のその他イベントは読み飛ばし（finally で解放）
            }
            finally
            {
                // どの分岐を通過・脱出しても確実に単一解放する
                $ffi->quiche_h3_event_free($ev_object);
            }
        }

        // QUIC が送信すべきデータがあるか確認（ACKなど）と送信処理
        $this->resolveQuicSendPacket($p_param, $tmp['_role'], $ffi, $conn, $tmp['_quic']['tx_queue']);

        // CONNECT 成功時の後続処理（送信処理を走らせた後に安全にリターン）
        if($is_connected)
        {
            // CONNECT 成功 → WebTransport セッション ready
            $tmp['_webtransport']['ready'] = true;

            $p_param->setTempBuff($tmp);
            $this->connected($p_param);
            return null; // 次の常駐メインループフェーズへ遷移（ステータス完了）
        }

        // CONNECT 応答待ち（継続）
        return $p_param->getStatusName();
    }

    /**
     * コネクション完了時の処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    protected function connected(ParameterForWebtransport $p_param)
    {
        return;
    }
}
