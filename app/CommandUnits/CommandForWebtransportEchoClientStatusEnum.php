<?php
/**
 * コマンドUNITステータス名のENUMファイル
 * 
 * WebTransportエコークライアント用
 */

namespace App\CommandUnits;


use SocketManager\Library\StatusEnum;


/**
 * コマンドUNITステータス名定義
 * 
 * WebTransportエコークライアント用
 */
enum CommandForWebtransportEchoClientStatusEnum: string
{
    /**
     * @var string 処理開始時のステータス名
     */
    case START = StatusEnum::START->value;

}
