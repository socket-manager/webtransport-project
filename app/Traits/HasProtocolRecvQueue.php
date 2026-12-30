<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use FFI;
use SplQueue;
use Throwable;

use App\Enums\Role;
use App\Enums\WebtransportCloseCode;
use App\Enums\RecvType;
use App\Enums\StreamType;
use App\Enums\StreamState;
use App\ProtocolUnits\H3Event;
use App\UnitParameter\ParameterForWebtransport;


/**
 * プロトコルUNIT（RECVキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 * @property mixed $packet_buff_size アロケーションフリーパケットバッファサイズ
 * @property mixed $packet_buff アロケーションフリーパケットバッファ
 * @property mixed $recv_addr_reusable アロケーションフリー受信用永続データ領域
 * @property mixed $recv_local_sockaddr_in アロケーションフリー受信先sockaddr_in領域
 * @property mixed $recv_remote_sockaddr_in アロケーションフリー受信元sockaddr_in領域
 * @property mixed $recv_framing_max_size アロケーションフリーフレーミングサイズ（受信用）
 * @property mixed $h3_event_ptr_reusable アロケーションフリーHTTP/3イベント受け取り用ポインタバッファ
 * @property mixed $framing_recv_buff アロケーションフリーフレーミング受信バッファ
 */
trait HasProtocolRecvQueue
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
     * フレーミング処理の共通エントリーポイント
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param string                   &$p_buff 未処理データを保持するバッファ（参照渡し）
     * @return array 完成したメッセージの配列
     */
    abstract public function executeFramer(ParameterForWebtransport $p_param, string &$p_buff): array;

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
     * 受信処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function recvQuicRecv(ParameterForWebtransport $p_param): ?string
    {
        // データ受信
        $data = null;
        $remote_host = '';
        $remote_port = -1;
        $bytes = $p_param->protocol()->recvfrom($data, $remote_host, $remote_port);
        if($bytes === false)
        {
            $p_param->close(WebtransportCloseCode::RECV_UDP_FAILED->toCloseParameter(), false);
        }
        if($bytes === null)
        {
            return $p_param->getStatusName();
        }

        // --- 一時領域および FFI インスタンスの取得 ---
        $tmp        = $p_param->getTempBuff(['_quic', '_webtransport', '_role', '_streams', '_streams_names', '_datagram']);
        $conn       = $tmp['_quic']['conn'];
        $h3_conn    = $tmp['_quic']['h3_conn'];
        $session_id = $tmp['_webtransport']['capsule_stream_id'];
        $role       = $tmp['_role'];    // Role::SERVER / Role::CLIENT
        $ffi        = $this->ffi;

        // 受信用アドレス情報のセット
        $local_host = '';
        $local_port = -1;
        $p_param->getLocalAddr($local_host, $local_port);
        $this->recv_local_sockaddr_in->sin_port = $this->htons($local_port);
        $this->recv_local_sockaddr_in->sin_addr->s_addr = $this->inet_addr($local_host);
        $this->recv_remote_sockaddr_in->sin_port = $this->htons($remote_port);
        $this->recv_remote_sockaddr_in->sin_addr->s_addr = $this->inet_addr($remote_host);

        // 受信パケットを QUIC レイヤーに取り込み
        FFI::memcpy($this->packet_buff, $data, $bytes);
        $rc = $ffi->quiche_conn_recv(
            $conn,
            $this->packet_buff,
            $bytes,
            FFI::addr($this->recv_addr_reusable)
        );

        if($rc < 0 && $rc !== -1) // -1 は QUICHE_ERR_DONE (正常)
        {
            $p_param->close(WebtransportCloseCode::RECV_QUIC_FAILED->toCloseParameter(), false);
        }

        // 相手からの明示的な切断チェック
        if($ffi->quiche_conn_is_closed($conn))
        {
            $this->shutdownClosedQuic($p_param);
        }

        // 各種設定値
        $framing_max_size = $this->recv_framing_max_size;

        // ディスクリプタ構造の初期化・復元
        $desc = [
            '_streams'       => $tmp['_streams']       ?? [],
            '_streams_names' => $tmp['_streams_names'] ?? [],
            '_datagram'      => $tmp['_datagram']      ?? [
                'recv_buf' => '',
            ],
        ];

        // ------------------------------------------------------------
        // 1. DATAGRAM をすべて吸い出す（QUIC トランスポート層 API + Quarter Stream ID 解析）
        // ------------------------------------------------------------
        $expected_quarter_id = $session_id >> 2;
        while(true)
        {
            $read = $ffi->quiche_conn_dgram_recv(
                $conn,
                $this->packet_buff,
                $this->packet_buff_size
            );

            if($read === -1) // QUICHE_ERR_DONE
            {
                break;
            }
            if($read < 0)
            {
                $p_param->close(WebtransportCloseCode::RECV_DATAGRAM_FAILED->toCloseParameter(), false);
            }

            $raw_dgram = FFI::string($this->packet_buff, $read);

            // 先頭の Quarter Stream ID (QUIC Varint) を解析・検証
            $varint_info = $this->decodeVarint($raw_dgram, 0);
            if($varint_info === null)
            {
                // 不正なVarintヘッダ → 即遮断
                $p_param->close(WebtransportCloseCode::RECV_DATAGRAM_INVALID_QUARTER_ID->toCloseParameter(), false);
            }

            [$quarter_id, $offset] = $varint_info;
            if($quarter_id !== $expected_quarter_id)
            {
                // 自セッション以外の Quarter Stream ID → 即遮断
                $p_param->close(WebtransportCloseCode::RECV_DATAGRAM_SESSION_MISMATCH->toCloseParameter(), false);
            }

            // Quarter Stream ID を除いた実ペイロードを追加
            $payload = ($offset === $read) ? '' : substr($raw_dgram, $offset);
            if($payload !== '')
            {
                $desc['_datagram']['recv_buf'] .= $payload;
            }

            // 最大サイズ超過チェック
            if(strlen($desc['_datagram']['recv_buf']) > $framing_max_size)
            {
                $p_param->close(WebtransportCloseCode::RECV_DATAGRAM_BUFFER_OVERFLOW->toCloseParameter(), false);
            }

            // フレーミング（不正データ時は例外キャッチして即切断）
            $messages = [];
            try
            {
                $bufref   = &$desc['_datagram']['recv_buf'];
                $messages = $this->executeFramer($p_param, $bufref);
            }
            catch(Throwable $p_e)
            {
                $p_param->close(WebtransportCloseCode::RECV_DATAGRAM_FRAMING_FAILED->toCloseParameter($p_e->getMessage()), false);
            }

            foreach($messages as $message)
            {
                $p_param->setRecvStack([
                    'type'      => RecvType::DATAGRAM,
                    'stream_id' => null,
                    'data'      => $message,
                ]);
            }
        }

        // ------------------------------------------------------------
        // 3. WebTransport データストリーム（Uni / Bidi）を生 QUIC ストリームから吸い出す
        // ------------------------------------------------------------
        $fin_c    = $ffi->new("bool");
        $err_c    = $ffi->new("uint64_t");
        $fin_addr = FFI::addr($fin_c);
        $err_addr = FFI::addr($err_c);

        while(true)
        {
            $sid = $ffi->quiche_conn_stream_readable_next($conn);
            if($sid < 0)
            {
                break;
            }
            $sid = (int)$sid;

            // CONNECT ストリームは H3 層管理のため除外
            if($sid === $session_id)
            {
                continue;
            }

            // ストリーム構造の初期化
            if(!isset($desc['_streams'][$sid]))
            {
                $stype = StreamType::getType($sid, $role);

                // 相手が送信できないストリーム種別（SELF_UNI）への受信はプロトコル違反
                if(!$stype->canRemoteSend())
                {
                    $p_param->close(WebtransportCloseCode::RECV_STREAM_INVALID_DIRECTION->toCloseParameter(), false);
                }

                $desc['_streams'][$sid] = [
                    'recv_buf'      => '',
                    'state'         => StreamState::OPEN,
                    'type'          => $stype,
                    'name'          => null,
                    'header_parsed' => false,   // WebTransport 先頭ヘッダ（0x54 / 0x41 + SessionID）解析済みフラグ
                ];
            }

            // ストリームからデータを限界まで吸い出す
            while(true)
            {
                $fin_c->cdata = false;
                $read = $ffi->quiche_conn_stream_recv(
                    $conn,
                    $sid,
                    $this->framing_recv_buff,
                    $framing_max_size,
                    $fin_addr,
                    $err_addr
                );
                if($read === -1) // QUICHE_ERR_DONE (現パケット分は読み尽くした)
                {
                    break;
                }
                if($read < 0)
                {
                    // QUICHE_ERR_STREAM_RESET (-16) 等
                    $p_param->close(WebtransportCloseCode::RECV_STREAM_FAILED->toCloseParameter($read), false);
                }
                if($read > 0)
                {
                    // 無視対象ストリーム（HTTP/3 GREASE 等）はバッファに溜めず即破棄
                    if($desc['_streams'][$sid]['ignore_stream'] ?? false)
                    {
                        if($fin_c->cdata)
                        {
                            unset($desc['_streams'][$sid]);
                            break;
                        }
                        continue;
                    }
                    $chunk = FFI::string($this->framing_recv_buff, $read);
                    $desc['_streams'][$sid]['recv_buf'] .= $chunk;
                }

                // 最大サイズ超過チェック
                if(strlen($desc['_streams'][$sid]['recv_buf']) > $framing_max_size)
                {
                    $p_param->close(WebtransportCloseCode::RECV_STREAM_BUFFER_OVERFLOW->toCloseParameter(), false);
                }

                // --- WebTransport 先頭ヘッダ（Uni: 0x54 + SessionID / Bidi: 0x41 + SessionID）の検証・スキップ ---
                if(!$desc['_streams'][$sid]['header_parsed'])
                {
                    $buf = $desc['_streams'][$sid]['recv_buf'];
                    $buf_len = strlen($buf);
                    if($buf_len > 0)
                    {
                        $stype = $desc['_streams'][$sid]['type'];
                        $expected_signal = ($stype === StreamType::REMOTE_UNI) ? 0x54 : 0x41;

                        // 先頭 Signal (Varint: 0x54 は 2バイト 0x40 0x54, 0x41 は 2バイト 0x40 0x41 となる点に注意)
                        $sig_info = $this->decodeVarint($buf, 0);
                        if($sig_info === null)
                        {
                            // Varint の続き待ち（FIN 済みなら不正ストリーム）
                            if($fin_c->cdata)
                            {
                                $p_param->close(WebtransportCloseCode::RECV_STREAM_INCOMPLETE_SIGNAL->toCloseParameter(), false);
                            }
                            break;
                        }

                        [$signal_val, $sig_len] = $sig_info;

                        // REMOTE_UNI の場合、HTTP/3 制御・QPACK (0x00〜0x03) や GREASE ストリームが混在する
                        if($stype === StreamType::REMOTE_UNI && $signal_val !== 0x54)
                        {
                            // HTTP/3 GREASE ストリーム (0x1f * N + 0x21) または H3 制御ストリームは仕様上無視して読み捨てる
                            if($fin_c->cdata)
                            {
                                unset($desc['_streams'][$sid]);
                                break;
                            }
                            $desc['_streams'][$sid]['ignore_stream'] = true;
                            $desc['_streams'][$sid]['recv_buf'] = '';
                            $desc['_streams'][$sid]['header_parsed'] = true;
                            continue;
                        }

                        if($signal_val !== $expected_signal)
                        {
                            $p_param->close(WebtransportCloseCode::RECV_STREAM_INVALID_SIGNAL->toCloseParameter(), false);
                        }

                        // 続く Session ID (Varint) の解析
                        $sess_info = $this->decodeVarint($buf, $sig_len);
                        if($sess_info === null)
                        {
                            // Session ID の続き待ち
                            if($fin_c->cdata)
                            {
                                $p_param->close(WebtransportCloseCode::RECV_STREAM_INCOMPLETE_SESSION_ID->toCloseParameter(), false);
                            }
                            break;
                        }

                        [$recv_session_id, $sess_len] = $sess_info;
                        if($recv_session_id !== $session_id)
                        {
                            $p_param->close(WebtransportCloseCode::RECV_STREAM_SESSION_MISMATCH->toCloseParameter(), false);
                        }

                        // ヘッダ全バイトをバッファから除去し、解析完了マークを立てる
                        $total_hdr_len = $sig_len + $sess_len;
                        $desc['_streams'][$sid]['recv_buf'] = ($total_hdr_len === $buf_len) ? '' : substr($buf, $total_hdr_len);
                        $desc['_streams'][$sid]['header_parsed'] = true;
                    }
                }

                // ヘッダ解析完了後、実ペイロードがあれば都度フレーミング
                if($desc['_streams'][$sid]['header_parsed'] && $desc['_streams'][$sid]['recv_buf'] !== '')
                {
                    $messages = [];
                    try
                    {
                        $bufref   = &$desc['_streams'][$sid]['recv_buf'];
                        $messages = $this->executeFramer($p_param, $bufref);
                    }
                    catch(Throwable $p_e)
                    {
                        $p_param->close(WebtransportCloseCode::RECV_STREAM_FRAMING_FAILED->toCloseParameter($p_e->getMessage()), false);
                    }

                    foreach($messages as $message)
                    {
                        $p_param->setRecvStack([
                            'type'      => RecvType::STREAM,
                            'stream_id' => $sid,
                            'data'      => $message,
                        ]);
                    }
                }

                // --- ストリーム終端（FIN）検知 ---
                if($fin_c->cdata)
                {
                    // 未完成の不完全なデータ断片は破棄
                    $desc['_streams'][$sid]['recv_buf'] = '';

                    // ユーザーレイヤーへ FIN イベントを通知
                    $p_param->setRecvStack([
                        'type'      => RecvType::STREAM_FIN,
                        'stream_id' => $sid,
                        'data'      => null,
                    ]);

                    //--- 状態遷移とクリーンアップの判定 ---

                    /**
                     * @var StreamType ストリームタイプ
                     */
                    $stype = $desc['_streams'][$sid]['type'];
                    if($stype === StreamType::REMOTE_UNI)
                    {
                        // remote → self の単方向は即完全クローズ
                        $desc['_streams'][$sid]['state'] = StreamState::CLOSED;
                    }
                    else
                    {
                        // 双方向（REMOTE_BIDI / SELF_BIDI）
                        if($desc['_streams'][$sid]['state'] === StreamState::SELF_CLOSED)
                        {
                            $desc['_streams'][$sid]['state'] = StreamState::CLOSED;
                        }
                        else
                        {
                            $desc['_streams'][$sid]['state'] = StreamState::REMOTE_CLOSED;
                        }
                    }

                    if($desc['_streams'][$sid]['state'] === StreamState::CLOSED)
                    {
                        if(isset($desc['_streams'][$sid]['name']))
                        {
                            $del_name = $desc['_streams'][$sid]['name'];
                            unset($desc['_streams_names'][$del_name]);
                        }
                        unset($desc['_streams'][$sid]);
                    }
                    break;
                }
            }
        }

        // ------------------------------------------------------------
        // 2. HTTP/3 制御・CONNECT ストリーム（Capsule 用）のイベント処理
        // ------------------------------------------------------------
        while(true)
        {
            $sid = $ffi->quiche_h3_conn_poll($h3_conn, $conn, FFI::addr($this->h3_event_ptr_reusable));
            if($sid === -1)
            {
                break;
            }

            if($sid < 0)
            {
                $p_param->close(
                    WebtransportCloseCode::RECV_H3_POLL_FAILED->toCloseParameter((string)$sid),
                    false
                );
            }

            $ev_object = $this->h3_event_ptr_reusable;
            try
            {
                $ev_type = $ffi->quiche_h3_event_type($ev_object);

                // CONNECT ストリーム（Capsule ストリーム）上のイベント
                if($sid === $session_id)
                {
                    if($ev_type === H3Event::DATA->value)
                    {
                        // Capsule データ（CLOSE_WEBTRANSPORT_SESSION 等）の読み出し
                        while(true)
                        {
                            $read = $ffi->quiche_h3_recv_body(
                                $h3_conn,
                                $conn,
                                $sid,
                                $this->framing_recv_buff,
                                $framing_max_size
                            );
                            if($read === -1)
                            {
                                break;
                            }
                            if($read < 0)
                            {
                                $p_param->close(WebtransportCloseCode::RECV_CAPSULE_FAILED->toCloseParameter(), false);
                            }
                        }
                    }
                    else
                    if($ev_type === H3Event::FINISHED->value || $ev_type === H3Event::RESET->value)
                    {
                        // CONNECT ストリームが閉じられた = WebTransport セッション終了
                        $p_param->close(WebtransportCloseCode::RECV_SESSION_STREAM_CLOSED->toCloseParameter(), false);
                    }
                }
                else
                if($ev_type === H3Event::GOAWAY->value)
                {
                    $p_param->close(WebtransportCloseCode::RECV_H3_GOAWAY->toCloseParameter(), false);
                }
            }
            finally
            {
                // どの分岐を通過・脱出しても確実に単一解放する
                $ffi->quiche_h3_event_free($ev_object);
            }
        }

        // ------------------------------------------------------------
        // 4. 送信処理（ACK等の即時返送・ハングアップ防止の盾）
        // ------------------------------------------------------------
        $this->resolveQuicSendPacket($p_param, $role, $ffi, $conn, $tmp['_quic']['tx_queue']);

        // 状態をまとめて永続化保存
        $tmp['_streams']       = $desc['_streams'];
        $tmp['_streams_names'] = $desc['_streams_names'];
        $tmp['_datagram']      = $desc['_datagram'];
        $p_param->setTempBuff($tmp);
        return null;
    }

    /**
     * 【ヘルパー】QUIC/HTTP3 仕様（RFC 9000 Section 16）準拠の可変長整数デコード
     *
     * @param string $p_buf    バイナリバッファ
     * @param int    $p_offset 読み取り開始オフセット
     * @return ?array{0: int, 1: int} [デコードされた整数値, 消費バイト数]（バイト不足時は null）
     */
    private function decodeVarint(string $p_buf, int $p_offset): ?array
    {
        $buf_len = strlen($p_buf);
        if($p_offset >= $buf_len)
        {
            return null;
        }

        $first = ord($p_buf[$p_offset]);
        $prefix = $first >> 6;
        $length = 1 << $prefix; // 1, 2, 4, 8 バイト
        if($p_offset + $length > $buf_len)
        {
            return null; // まだ必要なバイト数が揃っていない
        }
        if($length === 1)
        {
            return [$first & 0x3F, 1];
        }
        if($length === 2)
        {
            $val = (($first & 0x3F) << 8) | ord($p_buf[$p_offset + 1]);
            return [$val, 2];
        }
        if($length === 4)
        {
            $unpacked = unpack('N', substr($p_buf, $p_offset, 4))[1];
            return [$unpacked & 0x3FFFFFFF, 4];
        }

        // 8バイト（62ビット整数）
        $high = unpack('N', substr($p_buf, $p_offset, 4))[1] & 0x3FFFFFFF;
        $low  = unpack('N', substr($p_buf, $p_offset + 4, 4))[1];
        return [($high << 32) | $low, 8];
    }
}
