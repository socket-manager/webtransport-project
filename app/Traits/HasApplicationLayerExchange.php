<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use Closure;

use SocketManager\Library\PureUdp\SocketManagerParameter;

use App\Enums\StreamState;
use App\Enums\RecvType;
use App\Enums\StreamType;
use App\UnitParameter\IStreamIdOrder;
use App\UnitParameter\StreamIdOrder;
use App\UnitParameter\ParameterForWebtransport;


/**
 * アプリ層の送受信API
 * 
 * @property string $cid 接続ID
 */
trait HasApplicationLayerExchange
{
    //--------------------------------------------------------------------------
    // プロトタイプ宣言
    //--------------------------------------------------------------------------

    /**
     * テンポラリバッファの取得
     * 
     * @param array $p_prop プロパティ（キー）のリスト
     * @param ?string $p_cid 接続ID
     * @return mixed バッファデータ or null（空）
     */
    abstract public function getTempBuff(array $p_prop, ?string $p_cid = null);

    /**
     * テンポラリバッファの設定
     * 
     * @param array $p_prop プロパティのリスト
     * @param ?string $p_cid 接続ID
     */
    abstract public function setTempBuff(array $p_prop, ?string $p_cid = null);

    /**
     * 処理対象の受信データを取得
     * 
     * @return mixed 受信データ or null（データなし）
     */
    abstract public function getRecvData();

    /**
     * 送信データスタックへ設定
     * 
     * ※基本的に送受信スタック内のペイロードデータはシリアライズ化されている事を前提とする
     * 
     * @param mixed $p_data 設定するデータ
     * @param ?string $p_cid 設定したい接続ID
     */
    abstract public function setSendStack($p_data = null, ?string $p_cid = null);

    /**
     * 全接続の送信データスタックへ設定
     * 
     * ※基本的に送受信スタック内のペイロードデータはシリアライズ化されている事を前提とする
     * 
     * @param mixed $p_data 送信データ
     * @param bool $p_self_remove 自身のディスクリプタの除外フラグ
     * @param mixed $p_fnc 処理対象の接続ID評価コールバック
     * @param mixed $p_param コールバックのパラメータ
     */
    abstract public function setSendStackAll($p_data, bool $p_self_remove = false, $p_fnc = null, $p_param = null);


    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /** @var StreamIdOrder $stream_id_order ブロードキャスト用送信APIクラスのインスタンス*/
    private StreamIdOrder $stream_id_order;

    /** @var StreamType $fallback_stream_type フォールバック用ストリームタイプ */
    private StreamType $fallback_stream_type;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * アプリ層の送受信API初期化
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param StreamType $p_fallback_stream_type フォールバック用ストリームタイプ
     */
    protected function initializeApplicationLayerExchange(ParameterForWebtransport $p_param, StreamType $p_fallback_stream_type)
    {
        $this->fallback_stream_type = $p_fallback_stream_type;
        $this->stream_id_order = new StreamIdOrder($p_param, $p_fallback_stream_type);
    }


    //--------------------------------------------------------------------------
    //- ヘッダ情報取得
    //--------------------------------------------------------------------------

    /**
     * ヘッダ情報取得
     * 
     * @param string $p_name ヘッダ名
     * @return ?string ヘッダの値 or null（存在しない）
     */
    public function getHeader(string $p_name): ?string
    {
        $tmp = $this->getTempBuff(['_webtransport']);
        return $tmp['_webtransport']['headers'][strtolower($p_name)] ?? null;
    }

    /**
     * ヘッダ情報一覧取得
     * 
     * @return array ヘッダ一覧（連想配列）
     */
    public function getHeaders(): array
    {
        $tmp = $this->getTempBuff(['_webtransport']);
        return $tmp['_webtransport']['headers'] ?? [];
    }


    //--------------------------------------------------------------------------
    //- ストリーム状態取得
    //--------------------------------------------------------------------------

    /**
     * ストリーム状態取得
     * 
     * @param int $p_sid ストリームID
     * @return ?array 状態データ連想配列 or null（ストリームなし）
     */
    public function getStreamState(int $p_sid): ?array
    {
        $tmp = $this->getTempBuff(['_streams']);
        if(!isset($tmp['_streams'][$p_sid]))
        {
            return null;
        }
        $fin_sent = $fin_recv = null;
        if($tmp['_streams'][$p_sid]['state'] === StreamState::OPEN)
        {
            $fin_sent = $fin_recv = false;
        }
        else
        if($tmp['_streams'][$p_sid]['state'] === StreamState::REMOTE_CLOSED)
        {
            $fin_sent = false;
            $fin_recv = true;
        }
        else
        if($tmp['_streams'][$p_sid]['state'] === StreamState::SELF_CLOSED)
        {
            $fin_sent = true;
            $fin_recv = false;
        }
        else
        if($tmp['_streams'][$p_sid]['state'] === StreamState::CLOSED)
        {
            $fin_sent = $fin_recv = true;
        }
        return
        [
            'sid'      => $p_sid,
            'name'     => $tmp['_streams'][$p_sid]['name'],
            'fin_sent' => $fin_sent,
            'fin_recv' => $fin_recv,
            'sendable' => $tmp['_streams'][$p_sid]['type']->canSelfSend(),
            'recvable' => $tmp['_streams'][$p_sid]['type']->canRemoteSend()
        ];
    }

    /**
     * ストリーム状態一覧取得
     *
     * @return array 全状態データ連想配列のリスト
     */
    public function getStreamStateAll(): array
    {
        $ret = [];
        $tmp = $this->getTempBuff(['_streams']);
        $streams = $tmp['_streams'];
        foreach($streams as $sid => $inf)
        {
            $ret[] = $this->getStreamState($sid);
        }
        return $ret;
    }


    //--------------------------------------------------------------------------
    //- パケット送受信（ストリーム／データグラムの区別が不要な場合）
    //--------------------------------------------------------------------------

    /**
     * 受信データの取得（フレーミング後のペイロードデータを返す）
     * 
     * 個別のストリーム／データグラムを意識せずに受信データを取得したストリーム／データグラムへ送信データを流したい時にsetPacketとセットで使う
     * 
     * @return mixed 受信データ or null（データなし）
     */
    public function getPacket()
    {
        $dat = $this->getRecvData();
        if($dat === null)
        {
            return null;
        }

        $tmp = $this->getTempBuff(['_packets']);
        
        // 最古のものから順に取り出せるよう、内部キューの末尾にコンテキストを一撃追加
        $tmp['_packets'][] = [
            'type'      => $dat['type'],
            'stream_id' => $dat['stream_id']
        ];
        
        $this->setTempBuff($tmp);
        return $dat['data'];
    }

    /**
     * 受信したストリーム／データグラムへ送信データを設定する
     * 
     * getPacketで溜まった内部キューの先頭（最古）からコンテキストを自動抽出し、そのまま送り返します。
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     * @return bool true（成功） or false（失敗）
     */
    public function setPacket($p_dat, bool $p_fin = false): bool
    {
        $tmp = $this->getTempBuff(['_packets']);
        
        // 厳密な判定：キューが空（空配列）の場合は応答対象がないため即時弾く
        if($tmp['_packets'] === [])
        {
            return false;
        }

        // 配列の先頭（＝一番古い受信パケットのコンテキスト）を破壊的に最速取り出し
        $ctx = array_shift($tmp['_packets']);

        $data = [
            'type' => $ctx['type'],
            'data' => $p_dat
        ];
        
        if($ctx['type'] === RecvType::STREAM)
        {
            $stream = $this->getTempBuff(['_streams']);

            if(!isset($stream['_streams'][$ctx['stream_id']]))
            {
                return false;
            }

            if(!$stream['_streams'][$ctx['stream_id']]['type']->canSelfSend())
            {
                $this->setTempBuff($tmp);
                return false;
            }

            $data['targets'] = [
                [
                    'stream_id' => $ctx['stream_id'], 
                    'type'      => $this->fallback_stream_type, 
                    'fin'       => $p_fin
                ]
            ];
        }
        
        $this->setSendStack($data);
        $this->setTempBuff($tmp);
        return true;
    }


    //--------------------------------------------------------------------------
    //- 名前バインド
    //--------------------------------------------------------------------------

    /**
     * ストリームIDに対して一意の名前を紐付ける
     * 
     * @param string $p_nam ユーザーランドで定義する識別名
     * @param int $p_sid マッピング対象のストリームID
     * @return bool true（成功） or false（失敗）
     */
    public function bindStreamName(string $p_nam, int $p_sid): bool
    {
        $tmp = $this->getTempBuff(['_streams', '_streams_names']);
        
        if(!isset($tmp['_streams'][$p_sid]))
        {
            return false;
        }
        else
        if(isset($tmp['_streams_names'][$p_nam]))
        {
            return false;
        }
        else
        {
            // _streams内部にnameを直接追加し、逆引きマップと同期（階層の多段化を徹底排除）
            $tmp['_streams'][$p_sid]['name'] = $p_nam;
            $tmp['_streams_names'][$p_nam] = $p_sid;
            
            $this->setTempBuff($tmp);
            return true;
        }
    }


    //--------------------------------------------------------------------------
    //- 送受信全般
    //--------------------------------------------------------------------------

    /**
     * 双方向ストリームの作成／送信
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function createBidirectionalStream($p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => -1, 'type' => StreamType::SELF_BIDI, 'fin' => $p_fin],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * 双方向ストリームの作成／送信（名前付き）
     * 
     * @param string $p_nam ストリーム名
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function createBidirectionalStreamNamed(string $p_nam, $p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => -1, 'type' => StreamType::SELF_BIDI, 'fin' => $p_fin, 'name' => $p_nam],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * 単方向ストリームの作成／送信
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function createUnidirectionalStream($p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => -1, 'type' => StreamType::SELF_UNI, 'fin' => $p_fin],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * 単方向ストリームの作成／送信（名前付き）
     * 
     * @param string $p_nam ストリーム名
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function createUnidirectionalStreamNamed(string $p_nam, $p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => -1, 'type' => StreamType::SELF_UNI, 'fin' => $p_fin, 'name' => $p_nam],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * データ受信
     * 
     * getPacketとは違い、受信後すぐに破棄される
     * 
     * @param ?int &$p_sid ストリームID（データグラムの場合にnullがセットされる）
     * @param ?string &$p_nam ストリーム名（名前がない場合にnullがセットされる）
     * @return mixed 受信データ or null（データなし）
     */
    public function getOncePacket(?int &$p_sid, ?string &$p_nam = null)
    {
        $dat = $this->getRecvData();
        if($dat === null)
        {
            $p_sid = null;
            $p_nam = null;
            return null;
        }
        if($dat['type'] === RecvType::STREAM)
        {
            $p_sid = $dat['stream_id'];
            $tmp = $this->getTempBuff(['_streams']);
            $p_nam = $tmp['_streams'][$p_sid]['name'] ?? null;
        }
        else
        {
            $p_sid = null;
            $p_nam = null;
        }
        return $dat['data'];
    }

    /**
     * データグラムの送信
     * 
     * @param mixed $p_dat 送信データ
     */
    public function setDatagram($p_dat): void
    {
        $this->setSendStack([
            'type' => RecvType::DATAGRAM,
            'data' => $p_dat
        ]);
    }

    /**
     * ストリーム送信（ID指定）
     * 
     * @param int $p_sid ストリームID
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function setStreamReuse(int $p_sid, $p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => $p_sid, 'type' => $this->fallback_stream_type, 'fin' => $p_fin],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * ストリーム送信（名前付き）
     * 
     * @param string $p_nam ストリーム名
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function setStreamReuseNamed(string $p_nam, $p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => null, 'type' => $this->fallback_stream_type, 'fin' => $p_fin, 'name' => $p_nam],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * ストリーム送信（ID自動）
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_fin FINフラグ
     */
    public function setStreamAuto($p_dat, bool $p_fin = false): void
    {
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => [
                ['stream_id' => null, 'type' => $this->fallback_stream_type, 'fin' => $p_fin],
            ],
            'data' => $p_dat
        ]);
    }

    /**
     * 全ストリームブロードキャスト
     * 
     * @param mixed $p_dat 送信データ
     */
    public function setStreamAll($p_dat): void
    {
        $tmp = $this->getTempBuff(['_streams']);
        $streams = $tmp['_streams'];
        if($streams === [])
        {
            return;
        }
        $targets = [];
        foreach($streams as $sid => $inf)
        {
            $targets[] =
            [
                'stream_id' => $sid, 'type' => $this->fallback_stream_type, 'fin' => false
            ];
        }
        $this->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => $targets,
            'data' => $p_dat
        ]);
    }

    /**
     * 全ストリームブロードキャスト（コールバック付き）
     * 
     * @param Closure(SocketManagerParameter, IStreamIdOrder): void $p_fnc コールバック  
     * @param mixed $p_dat 送信データ
     */
    public function setStreamAllCallback($p_fnc, $p_dat): void
    {
        $p_fnc($this, $this->stream_id_order);
        $this->stream_id_order->setTargets($p_dat);
    }

    /**
     * 全コネクションのデータグラムブロードキャスト
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_self_remove 自身の接続の除外フラグ
     */
    public function setDatagramConnectionAll($p_dat, bool $p_self_remove = false): void
    {
        $this->setSendStackAll([
            'type' => RecvType::DATAGRAM,
            'data' => $p_dat,
        ], $p_self_remove);
    }

    /**
     * 全コネクションの全ストリームブロードキャスト
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_self_remove 自身の接続の除外フラグ
     */
    public function setStreamConnectionAll($p_dat, bool $p_self_remove = false): void
    {
        $tmp = $this->getTempBuff(['_streams']);
        $streams = $tmp['_streams'];
        if($streams === [])
        {
            return;
        }
        $targets = [];
        foreach($streams as $sid => $inf)
        {
            $targets[] =
            [
                'stream_id' => $sid, 'type' => $this->fallback_stream_type, 'fin' => false
            ];
        }
        $this->setSendStackAll([
            'type' => RecvType::STREAM,
            'targets' => $targets,
            'data' => $p_dat,
        ], $p_self_remove);
    }

    /**
     * 全接続の全ストリームブロードキャスト（コールバック付き）
     * 
     * @param Closure(SocketManagerParameter, IStreamIdOrder): void $p_fnc コールバック  
     * @param mixed $p_dat 送信データ
     * @param bool $p_self_remove 自身の接続の除外フラグ
     */
    public function setStreamConnectionAllCallback(callable $p_fnc, $p_dat, bool $p_self_remove = false): void
    {
        $p_fnc($this, $this->stream_id_order);
        $this->stream_id_order->setTargetsConnectionAll($p_dat, $p_self_remove);
    }
}
