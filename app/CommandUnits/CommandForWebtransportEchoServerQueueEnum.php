<?php
/**
 * コマンドUNITキュー名のENUMファイル
 * 
 * WebTransportエコーサーバー用
 */

namespace App\CommandUnits;


/**
 * コマンド部のキュー名定義
 * 
 * WebTransportエコーサーバー用
 */
enum CommandForWebtransportEchoServerQueueEnum: string
{
    case ECHO = 'echo';
}
