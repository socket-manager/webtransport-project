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
use App\Enums\RecvType;
use App\Enums\StreamState;
use App\Enums\StreamType;
use App\UnitParameter\ParameterForWebtransport;


/**
 * プロトコルUNIT（SENDキュー）
 * 
 * @property FFI $ffi FFIインスタンス
 * @property mixed $send_framing_max_size アロケーションフリーフレーミングサイズ（送信用）
 * @property mixed $framing_send_buff アロケーションフリーフレーミング送信バッファ
 * @property bool $auto_create_stream ストリーム再利用時の自動生成有無
 */
trait HasProtocolSendQueue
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
     * 送信（SEND）キュー側のUNIT実装
     * 
     * @param ParameterForWebtransport $p_param
     * @return ?string ステータス名
     */
    private function sendQuicSend(ParameterForWebtransport $p_param): ?string
    {
        // アプリ層の送信データを取得（シリアライザーによりフレーミング済み）
        $send = $p_param->protocol()->getSendData();
        if($send === null)
        {
            return null;
        }

        // ------------------------------------------------------------
        // 各種永続データの取得
        // ------------------------------------------------------------
        $tmp = $p_param->getTempBuff(['_quic', '_webtransport', '_role', '_streams', '_streams_names', '_next_stream_id', '_datagram']);
        $conn             = $tmp['_quic']['conn'];
        $session_id       = $tmp['_webtransport']['capsule_stream_id'];
        $role             = $tmp['_role'];            // Role::SERVER / Role::CLIENT
        $ffi              = $this->ffi;
        $framing_max_size = $this->send_framing_max_size;

        // 状態管理用ディスクリプタの復元・初期化
        $desc = [
            '_streams'        => $tmp['_streams']        ?? [],
            '_streams_names'  => $tmp['_streams_names']  ?? [],
            '_next_stream_id' => $tmp['_next_stream_id'] ?? [
                'bidi' => ($role === Role::CLIENT) ? 4 : 1,
                'uni'  => ($role === Role::CLIENT) ? 18 : 19,
            ],
            '_datagram'       => $tmp['_datagram']       ?? [
                'recv_buf' => '',
            ],
        ];

        // quiche_conn_stream_send の出力引数（uint64_t *out_error_code）をループ外で1回確保して再利用
        $out_err_c    = $ffi->new("uint64_t");
        $out_err_addr = FFI::addr($out_err_c);

        // WebTransport ヘッダプレフィックスを事前計算
        $dgram_quarter_prefix = $this->encodeVarint($session_id >> 2);
        $wt_uni_header        = $this->encodeVarint(0x54) . $this->encodeVarint($session_id);
        $wt_bidi_header       = $this->encodeVarint(0x41) . $this->encodeVarint($session_id);

        while(true)
        {
            // フレーミング最大サイズチェック
            $data     = $send['data'];
            $data_len = strlen($data);
            if($data_len > $framing_max_size)
            {
                $p_param->close(WebtransportCloseCode::SEND_FRAMING_SIZE_EXCEEDED->toCloseParameter(), false);
            }

            // ------------------------------------------------------------
            // DATAGRAM（Quarter Stream ID 付与 + QUIC トランスポート層送信）
            // ------------------------------------------------------------
            if($send['type'] === RecvType::DATAGRAM)
            {
                $payload     = $dgram_quarter_prefix . $data;
                $payload_len = strlen($payload);

                if($payload_len > $framing_max_size)
                {
                    $p_param->close(WebtransportCloseCode::SEND_DATAGRAM_SIZE_EXCEEDED->toCloseParameter(), false);
                }

                FFI::memcpy($this->framing_send_buff, $payload, $payload_len);
                $written = $ffi->quiche_conn_dgram_send($conn, $this->framing_send_buff, $payload_len);

                // QUICHE_ERR_DONE(-1: 送信キュー満杯) または QUICHE_ERR_BUFFER_TOO_SHORT / INVALID_STATE 等
                if($written < 0)
                {
                    $p_param->close(WebtransportCloseCode::SEND_DATAGRAM_FAILED->toCloseParameter("{$written}"), false);
                }
            }

            // ------------------------------------------------------------
            // STREAM（targets対応 + 生 QUIC ストリーム送信）
            // ------------------------------------------------------------
            else
            if($send['type'] === RecvType::STREAM)
            {
                $targets = $send['targets'] ?? [];

                foreach($targets as $t)
                {
                    $req_sid = $t['stream_id'] ?? null; // null / -1 / >=0
                    $stype   = $t['type']      ?? null; // SELF_BIDI / SELF_UNI / REMOTE_BIDI / null
                    $fin     = $t['fin']       ?? false;
                    $name    = $t['name']      ?? null;

                    // stream_id 自動選択（名前解決 / 既存再利用 / 新規採番）
                    $sid = $this->selectStreamId($ffi, $conn, $desc, $req_sid, $stype, $role, $name);
                    if($sid === null || $sid === -1)
                    {
                        // 指定ID・名前がクローズ済み/重複/未存在（null）、または peer_streams_left 上限制限（-1）に達した場合は切断
                        $p_param->close(WebtransportCloseCode::SEND_STREAM_CREATION_FAILED->toCloseParameter(), false);
                    }

                    // ディスクリプタ初期化
                    $new_stream = false;
                    if(!isset($desc['_streams'][$sid]))
                    {
                        if($name !== null)
                        {
                            $desc['_streams_names'][$name] = $sid;
                        }

                        $desc['_streams'][$sid] = [
                            'recv_buf'      => '',
                            'state'         => StreamState::OPEN,
                            'type'          => StreamType::getType($sid, $role),
                            'name'          => $name,
                            'header_parsed' => true, // 自分が新規作成したストリームは相手からの先頭ヘッダ受信待ち不要
                        ];
                        $new_stream = true;
                    }

                    // 自分が送信できないストリーム（REMOTE_UNI）ならエラー切断
                    if(!$desc['_streams'][$sid]['type']->canSelfSend())
                    {
                        $p_param->close(WebtransportCloseCode::SEND_STREAM_INVALID_DIRECTION->toCloseParameter(), false);
                    }

                    $payload     = $data;
                    $payload_len = $data_len;

                    // 【WebTransport 固有拡張】新規作成ストリームの初回送信時にカプセル化ヘッダを付与
                    // - SELF_UNI  : 0x54 (Varint: 0x40 0x54) + Session ID (Varint)
                    // - SELF_BIDI : 0x41 (Varint: 0x40 0x41) + Session ID (Varint)
                    if($new_stream)
                    {
                        $stream_type_obj = $desc['_streams'][$sid]['type'];
                        if($stream_type_obj === StreamType::SELF_UNI)
                        {
                            $payload     = $wt_uni_header . $data;
                            $payload_len = strlen($payload);
                        }
                        else
                        if($stream_type_obj === StreamType::SELF_BIDI)
                        {
                            $payload     = $wt_bidi_header . $data;
                            $payload_len = strlen($payload);
                        }
                    }

                    if($payload_len > $framing_max_size)
                    {
                        $p_param->close(WebtransportCloseCode::SEND_STREAM_SIZE_EXCEEDED->toCloseParameter(), false);
                    }

                    // WebTransport 仕様に基づき、生 QUIC ストリームへ直接書き込み
                    FFI::memcpy($this->framing_send_buff, $payload, $payload_len);
                    $out_err_c->cdata = 0;
                    $written = $ffi->quiche_conn_stream_send(
                        $conn,
                        $sid,
                        $this->framing_send_buff,
                        $payload_len,
                        $fin,
                        $out_err_addr
                    );

                    // 負値エラー（QUICHE_ERR_DONE=-1, STREAM_STOPPED=-15, FLOW_CONTROL=-11 等）または部分書き込み検知
                    if($written < 0 || $written < $payload_len)
                    {
                        // バッファ溢れ・フロー制御枯渇・完全書き込み不能時は即時切断
                        $p_param->close(WebtransportCloseCode::SEND_STREAM_FAILED->toCloseParameter("{$written}/{$payload_len} sid={$sid} out_err_c={$out_err_c->cdata}"), false);
                    }

                    // FIN が指定されている場合は、ストリームの送信側状態を遷移
                    if($fin)
                    {
                        /** @var StreamType $stype_obj */
                        $stype_obj = $desc['_streams'][$sid]['type'];
                        if($stype_obj->canRemoteSend())
                        {
                            // 双方向ストリーム（SELF_BIDI / REMOTE_BIDI）の場合
                            if($desc['_streams'][$sid]['state'] === StreamState::REMOTE_CLOSED)
                            {
                                $desc['_streams'][$sid]['state'] = StreamState::CLOSED;
                            }
                            else
                            {
                                $desc['_streams'][$sid]['state'] = StreamState::SELF_CLOSED;
                            }
                        }
                        else
                        {
                            // 単方向ストリーム（SELF_UNI）の場合、相手からFINは来ないので即時完全クローズ
                            $desc['_streams'][$sid]['state'] = StreamState::CLOSED;
                        }

                        // 完全終了ならディスクリプタおよび名前マップから削除
                        if($desc['_streams'][$sid]['state'] === StreamState::CLOSED)
                        {
                            // _streams から消し去る前に、nameがバインドされているかを厳密判定
                            if(isset($desc['_streams'][$sid]['name']))
                            {
                                $del_name = $desc['_streams'][$sid]['name'];
                                unset($desc['_streams_names'][$del_name]);
                            }
                            unset($desc['_streams'][$sid]);
                        }
                    }
                }
            }

            // 送信データ抽出（1回のリクエスト処理ごとに即時フラッシュを実行して空き容量を最大化）
            $this->resolveQuicSendPacket($p_param, $role, $ffi, $conn, $tmp['_quic']['tx_queue']);
            break;
        }

        // streams / streams_names / next_stream_id / datagram を保存
        $tmp['_streams']        = $desc['_streams'];
        $tmp['_streams_names']  = $desc['_streams_names'];
        $tmp['_next_stream_id'] = $desc['_next_stream_id'];
        $tmp['_datagram']       = $desc['_datagram'];
        $p_param->setTempBuff($tmp);
        return null;
    }

    /**
     * STREAM 自動選択・新規採番ロジック（名前解決・SELF/REMOTE・BIDI/UNI + Role 対応）
     *
     * - name 指定 + stream_id = -1  : 「名前付き新規ストリーム作成」（同名既存ならエラーで null）
     * - name 指定 + stream_id = null: 「名前で既存検索、なければ auto_create_stream に従い新規作成」
     * - name なし + stream_id = -1  : 「新規ストリームを作りたい」明示指定
     * - name なし + stream_id = null: 「既存で送信可能なストリームがあれば再利用、なければ auto_create_stream に従い新規」
     * - stream_id >= 0              : 既存指定。存在しなければ auto_create_stream に従う
     *
     * @param FFI          $p_ffi
     * @param mixed        $p_conn
     * @param array        &$p_desc
     * @param ?int         $p_stream_id
     * @param ?StreamType  $p_stream_type
     * @param Role         $p_role
     * @param ?string      $p_name
     * @return ?int ストリームID、または -1（ピアのストリーム数上限超過）、無効状態時は null
     */
    private function selectStreamId(
        FFI $p_ffi,
        mixed $p_conn,
        array &$p_desc,
        ?int $p_stream_id,
        ?StreamType $p_stream_type,
        Role $p_role,
        ?string $p_name = null
    ): ?int
    {
        // ------------------------------------------------------------
        // 名前指定がある場合（$p_name !== null）
        // ------------------------------------------------------------
        if($p_name !== null)
        {
            // 明示的な新規作成指定（createBidirectionalStreamNamed / createUnidirectionalStreamNamed）
            if($p_stream_id === -1)
            {
                // すでに同名ストリームが存在する場合は一意性違反としてエラー
                if(isset($p_desc['_streams_names'][$p_name]))
                {
                    return null;
                }
                return $this->allocateNewStreamId($p_ffi, $p_conn, $p_desc, $p_stream_type, $p_role);
            }

            // 名前による既存ストリーム検索（setStreamReuseNamed 等）
            if(isset($p_desc['_streams_names'][$p_name]))
            {
                $sid = $p_desc['_streams_names'][$p_name];
                if(!isset($p_desc['_streams'][$sid]))
                {
                    return null;
                }
                if($p_desc['_streams'][$sid]['state'] === StreamState::SELF_CLOSED
                || $p_desc['_streams'][$sid]['state'] === StreamState::CLOSED)
                {
                    return null;
                }
                return $sid;
            }

            // 名前が見つからなかった場合は auto_create_stream に従ってフォールバック生成
            if(!$this->auto_create_stream)
            {
                return null;
            }
            return $this->allocateNewStreamId($p_ffi, $p_conn, $p_desc, $p_stream_type, $p_role);
        }

        // ------------------------------------------------------------
        // stream_id = null → 既存の「送信可能なストリーム」を再利用
        // ------------------------------------------------------------
        if($p_stream_id === null)
        {
            $reuse = $this->findOpenSendableStream($p_desc['_streams']);
            if($reuse !== null)
            {
                return $reuse;
            }

            // 再利用候補がない → auto_create_stream に従って新規生成へ
            if(!$this->auto_create_stream)
            {
                return null;
            }
            return $this->allocateNewStreamId($p_ffi, $p_conn, $p_desc, $p_stream_type, $p_role);
        }

        // ------------------------------------------------------------
        // 新規ストリーム採番（stream_id = -1）
        // ------------------------------------------------------------
        if($p_stream_id === -1)
        {
            return $this->allocateNewStreamId($p_ffi, $p_conn, $p_desc, $p_stream_type, $p_role);
        }

        // ------------------------------------------------------------
        // 既存 stream_id 指定（>= 0）
        // ------------------------------------------------------------
        if(isset($p_desc['_streams'][$p_stream_id]))
        {
            if($p_desc['_streams'][$p_stream_id]['state'] === StreamState::SELF_CLOSED
            || $p_desc['_streams'][$p_stream_id]['state'] === StreamState::CLOSED)
            {
                return null;
            }
            return $p_stream_id;
        }

        // ストリーム再利用時の自動生成有無判定
        if(!$this->auto_create_stream)
        {
            return null;
        }

        // 存在しない stream_id が指定された場合は新規採番としてフォールバック
        return $this->allocateNewStreamId($p_ffi, $p_conn, $p_desc, $p_stream_type, $p_role);
    }

    /**
     * QUIC RFC 9000 準拠のストリームID新規採番（+4インクリメント）とピア上限チェック
     *
     * @param FFI         $p_ffi
     * @param mixed       $p_conn
     * @param array       &$p_desc
     * @param ?StreamType $p_stream_type
     * @param Role        $p_role
     * @return int 新規ストリームID（上限超過時は -1）
     */
    private function allocateNewStreamId(
        FFI $p_ffi,
        mixed $p_conn,
        array &$p_desc,
        ?StreamType $p_stream_type,
        Role $p_role
    ): int
    {
        if($p_stream_type === StreamType::SELF_UNI)
        {
            // ピアが許可している単方向ストリーム残数をチェック
            if($p_ffi->quiche_conn_peer_streams_left_uni($p_conn) === 0)
            {
                return -1;
            }
            $sid = $p_desc['_next_stream_id']['uni'];
            $p_desc['_next_stream_id']['uni'] += 4;
            return $sid;
        }

        // デフォルトは SELF_BIDI
        if($p_ffi->quiche_conn_peer_streams_left_bidi($p_conn) === 0)
        {
            return -1;
        }

        $sid = $p_desc['_next_stream_id']['bidi'];

        // クライアントの Bidi ストリーム 0 は HTTP/3 CONNECT（session_id）で使用済みのためスキップ
        if($p_role === Role::CLIENT && $sid === 0)
        {
            $sid = 4;
        }

        $p_desc['_next_stream_id']['bidi'] = $sid + 4;
        return $sid;
    }

    /**
     * 「自分が送信可能で、かつ再利用可能な状態のストリーム」を探す
     *
     * @param array $p_streams
     * @return ?int 使える stream_id。見つからなかった時は null
     */
    private function findOpenSendableStream(array $p_streams): ?int
    {
        foreach($p_streams as $sid => $info)
        {
            /** @var StreamType  $type */
            $type  = $info['type'];

            /** @var StreamState $state */
            $state = $info['state'];

            // 方向的に自分が送信できないなら対象外
            if(!$type->canSelfSend())
            {
                continue;
            }

            switch($type)
            {
                case StreamType::REMOTE_BIDI:
                case StreamType::SELF_BIDI:
                    // 自分側がまだ閉じていないなら再利用可能
                    if($state === StreamState::OPEN || $state === StreamState::REMOTE_CLOSED)
                    {
                        return $sid;
                    }
                    break;
                case StreamType::SELF_UNI:
                    // 単方向（自分→相手）は OPEN のときだけ再利用
                    if($state === StreamState::OPEN)
                    {
                        return $sid;
                    }
                    break;
                case StreamType::REMOTE_UNI:
                    // canSelfSend() が false なのでここには来ない
                    break;
            }
        }
        return null;
    }

    /**
     * 【ヘルパー】QUIC/HTTP3 仕様（RFC 9000 Section 16）準拠の可変長整数エンコード
     *
     * @param int $p_val エンコード対象整数
     * @return string バイナリ文字列
     */
    private function encodeVarint(int $p_val): string
    {
        if($p_val <= 63)
        {
            return pack('C', $p_val);
        }
        else
        if($p_val <= 16383)
        {
            return pack('n', $p_val | 0x4000);
        }
        else
        if($p_val <= 1073741823)
        {
            return pack('N', $p_val | 0x80000000);
        }
        else
        {
            // 64ビット整数 (最大 2^62 - 1)
            $high = (($p_val >> 32) & 0xFFFFFFFF) | 0xC0000000;
            $low  = $p_val & 0xFFFFFFFF;
            return pack('NN', $high, $low);
        }
    }
}