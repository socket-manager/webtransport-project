<?php
/**
 * ブロードキャスト用送信APIクラスのファイル
 * 
 */

namespace App\UnitParameter;

use App\Enums\StreamType;
use App\Enums\RecvType;


/**
 * ブロードキャスト用送信APIクラス
 * 
 * IStreamIdOrderの実装
 */
final class StreamIdOrder implements IStreamIdOrder
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /** @var ParameterForWebtransport $param UNITパラメータ */
    private ParameterForWebtransport $param;

    /** @var StreamType $p_fallback_stream_type フォールバック用ストリームタイプ */
    private StreamType $fallback_stream_type;

    /** @var array $targets 送信ターゲット退避エリア */
    private array $targets = [];


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param StreamType $p_fallback_stream_type フォールバック用ストリームタイプ
     */
    public function __construct(ParameterForWebtransport $p_param, StreamType $p_fallback_stream_type)
    {
        $this->param = $p_param;
        $this->fallback_stream_type = $p_fallback_stream_type;
    }

    /**
     * ストリームIDを再利用
     * 
     * @param int $p_sid ストリームID
     * @param bool $p_fin FINフラグ
     */
    public function reuse(int $p_sid, bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => $p_sid,
            'type'      => $this->fallback_stream_type,
            'fin'       => $p_fin
        ];
    }

    /**
     * ストリーム名を解決して再利用対象へ追加
     * 
     * @param string $p_nam ストリーム識別名
     * @param bool $p_fin FINフラグ
     */
    public function reuseNamed(string $p_nam, bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => null,
            'type'      => $this->fallback_stream_type,
            'fin'       => $p_fin,
            'name'      => $p_nam
        ];
    }

    /**
     * ストリームIDを自動割り当て
     * 
     * @param bool $p_fin FINフラグ
     */
    public function auto(bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => null,
            'type'      => $this->fallback_stream_type,
            'fin'       => $p_fin
        ];
    }

    /**
     * ストリーム（双方向）の生成／送信
     * 
     * @param bool $p_fin FINフラグ
     */
    public function createBidirectional(bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => -1,
            'type'      => StreamType::SELF_BIDI,
            'fin'       => $p_fin
        ];
    }

    /**
     * 名前を指定してストリーム（双方向）の生成／送信
     * 
     * @param string $p_nam ストリーム識別名
     * @param bool $p_fin FINフラグ
     */
    public function createBidirectionalNamed(string $p_nam, bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => -1,
            'type'      => StreamType::SELF_BIDI,
            'fin'       => $p_fin,
            'name'      => $p_nam
        ];
    }

    /**
     * ストリーム（単方向）の生成／送信
     * 
     * @param bool $p_fin FINフラグ
     */
    public function createUnidirectional(bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => -1,
            'type'      => StreamType::SELF_UNI,
            'fin'       => $p_fin
        ];
    }

    /**
     * 名前を指定してストリーム（単方向）の生成／送信
     * 
     * @param string $p_nam ストリーム識別名
     * @param bool $p_fin FINフラグ
     */
    public function createUnidirectionalNamed(string $p_nam, bool $p_fin = false): void
    {
        $this->targets[] =
        [
            'stream_id' => -1,
            'type'      => StreamType::SELF_UNI,
            'fin'       => $p_fin,
            'name'      => $p_nam
        ];
    }

    /**
     * ターゲットリストを設定
     * 
     * @param mixed $p_dat 送信データ
     */
    public function setTargets($p_dat): void
    {
        $this->param->setSendStack([
            'type' => RecvType::STREAM,
            'targets' => $this->targets,
            'data' => $p_dat,
        ]);
        $this->targets = [];
    }

    /**
     * 全コネクションに対してターゲットリストを設定
     * 
     * @param mixed $p_dat 送信データ
     * @param bool $p_self_remove 自身の接続の除外フラグ
     */
    public function setTargetsConnectionAll($p_dat, bool $p_self_remove = false): void
    {
        $this->param->setSendStackAll([
            'type' => RecvType::STREAM,
            'targets' => $this->targets,
            'data' => $p_dat,
        ], $p_self_remove);
        $this->targets = [];
    }
}
