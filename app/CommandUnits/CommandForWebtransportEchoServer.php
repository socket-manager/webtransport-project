<?php
/**
 * ステータスUNIT登録クラスのファイル
 * 
 * モジュール管理クラスのsetCommandUnitsメソッドへ引き渡されるクラスのファイル
 */

namespace App\CommandUnits;

use SocketManager\Library\IEntryUnits;
use App\UnitParameter\ParameterForWebtransport;


/**
 * コマンドUNIT登録クラス
 * 
 * WebTrasportエコーサーバー用
 */
class CommandForWebtransportEchoServer implements IEntryUnits
{
    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    /**
     * @var array QUEUE_LIST キュー名のリスト
     */
    protected const QUEUE_LIST = [
        CommandForWebtransportEchoServerQueueEnum::ECHO->value
    ];

    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     */
    public function __construct()
    {
    }

    /**
     * キューリストの取得
     * 
     * @return array キュー名のリスト
     */
    public function getQueueList(): array
    {
        return (array)static::QUEUE_LIST;
    }

    /**
     * ステータスUNITリストの取得
     * 
     * @param string $p_que キュー名
     * @return array キュー名に対応するUNITリスト
     */
    public function getUnitList(string $p_que): array
    {
        $ret = [];

        if($p_que === CommandForWebtransportEchoServerQueueEnum::ECHO->value)
        {
            $ret[] = [
                'status' => CommandForWebtransportEchoServerStatusEnum::START->value,
                'unit' => $this->echo(...)
            ];
        }

        return $ret;
    }

    /**
     * エコー処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function echo(ParameterForWebtransport $p_param): ?string
    {
        $data = $p_param->getPacket();
        $w_ret = $p_param->setPacket($data);
        if($w_ret === false)
        {
            $p_param->setStreamAuto($data);
        }

        return null;
    }
}
