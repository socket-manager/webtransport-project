<?php
/**
 * コマンドUNITステータス名のENUMファイル
 * 
 * WebTransportエコーサーバー用
 */

namespace App\CommandUnits;


use SocketManager\Library\StatusEnum;


/**
 * コマンドUNITステータス名定義
 * 
 * WebTransportエコーサーバー用
 */
enum CommandForWebtransportEchoServerStatusEnum: string
{
    /**
     * @var string 処理開始時のステータス名
     */
    case START = StatusEnum::START->value;

}
