<?php
/**
 * UNITパラメータクラスのファイル
 * 
 * Webtransport版
 */

namespace App\UnitParameter;

use SocketManager\Library\PureUdp\SocketManagerParameter;

use App\Traits\HasApplicationLayerExchange;


/**
 * UNITパラメータクラス
 * 
 * UNITパラメータクラスのSocketManagerParameterをオーバーライドする
 */
class ParameterForWebtransport extends SocketManagerParameter
{
    use HasApplicationLayerExchange;

    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var array $framing framing type info
     */
    public array $framing;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     */
    public function __construct(array $p_conf)
    {
        parent::__construct();
        $this->framing = $p_conf['framing'];
        $this->initializeApplicationLayerExchange($this, $p_conf['fallback_stream_type']);
    }
}
