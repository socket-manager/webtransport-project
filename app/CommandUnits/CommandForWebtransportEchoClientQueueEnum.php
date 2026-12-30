<?php
/**
 * コマンドUNITキュー名のENUMファイル
 * 
 * WebTransportエコークライアント用
 */

namespace App\CommandUnits;


/**
 * コマンド部のキュー名定義
 * 
 * WebTransportエコークライアント用
 */
enum CommandForWebtransportEchoClientQueueEnum: string
{
    case ECHO = 'echo';
}
