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
 * WebTrasportエコークライアント用
 */
class CommandForWebtransportEchoClient implements IEntryUnits
{
    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    /**
     * @var array QUEUE_LIST キュー名のリスト
     */
    protected const QUEUE_LIST = [
        CommandForWebtransportEchoClientQueueEnum::ECHO->value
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

        if($p_que === CommandForWebtransportEchoClientQueueEnum::ECHO->value)
        {
            $ret[] = [
                'status' => CommandForWebtransportEchoClientStatusEnum::START->value,
                'unit' => $this->echo(...)
            ];
        }

        return $ret;
    }

    /**
     * エコーバック処理
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @return ?string 遷移先のステータス名 or null（遷移終了）
     */
    private function echo(ParameterForWebtransport $p_param): ?string
    {
        $data = $p_param->getPacket();
        if(is_array($data))
        {
            printf("recv data[".print_r($data, true)."]\n");
        }
        else
        {
            printf("recv data[{$data}]\n");
        }

        return null;
    }
}
