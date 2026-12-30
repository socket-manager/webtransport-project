<?php
/**
 * TICK UNITステータス名のENUMファイル
 * 
 * Webtransport用
 */

namespace App\TickUnits;

use SocketManager\Library\StatusEnum;


/**
 * TICK UNITステータス名定義
 * 
 * Webtransport用
 */
enum TickStatusEnum: string
{
    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    /**
     * @var string 処理開始時のステータス共通
     */
    case START = StatusEnum::START->value;

    /**
     * @var string 送信準備ステータス
     */
    case SEND_PREPARE = 'send_prepare';

    /**
     * @var string 送出ステータス
     */
    case SEND_FLUSH = 'send_flush';


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

}
