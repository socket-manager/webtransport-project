<?php
/**
 * プロトコル部のキュー名のENUMファイル
 * 
 * プロトコル部のキュー名は予約済
 */

namespace App\ProtocolUnits;

use SocketManager\Library\ProtocolQueueEnum;


/**
 * プロトコル部のキュー名定義
 * 
 * ProtocolQueueEnumでエイリアス設定
 */
enum ProtocolForWebtransportQueueEnum: string
{
    /**
     * @var string アクセプト時のキュー名
     */
    case ACCEPT = ProtocolQueueEnum::ACCEPT->value;

    /**
     * @var string コネクション時のキュー名
     */
    case CONNECT = ProtocolQueueEnum::CONNECT->value;

    /**
     * @var string 受信時のキュー名
     */
    case RECV = ProtocolQueueEnum::RECV->value;

    /**
     * @var string 送信時のキュー名
     */
    case SEND = ProtocolQueueEnum::SEND->value;

    /**
     * @var string 切断時のキュー名
     */
    case CLOSE = ProtocolQueueEnum::CLOSE->value;

    /**
     * @var string アライブチェック時のキュー名
     */
    case ALIVE = ProtocolQueueEnum::ALIVE->value;
}
