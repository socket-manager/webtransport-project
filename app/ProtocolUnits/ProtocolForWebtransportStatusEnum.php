<?php
/**
 * プロトコルUNITステータス名のENUMファイル
 * 
 * StatusEnumの定義を除いて自由定義
 */

namespace App\ProtocolUnits;


use SocketManager\Library\StatusEnum;


/**
 * プロトコルUNITステータス名定義
 * 
 * プロトコルUNITのステータス予約名はSTART（処理開始）のみ
 */
enum ProtocolForWebtransportStatusEnum: string
{
    /**
     * @var string 処理開始時のステータス共通
     */
    case START = StatusEnum::START->value;

    //--------------------------------------------------------------------------
    // ACCEPT/CONNECTキュー共通
    //--------------------------------------------------------------------------

    /**
     * @var string データ受信待ちとestablished判定
     */
    case WAIT_ESTABLISHED_CHECK = 'wait_established_check';

    //--------------------------------------------------------------------------
    // ACCEPTキュー
    //--------------------------------------------------------------------------

    /**
     * @var string ポーリングしながらH3_EVENT_HEADERSイベントが来るのを待ってレスポンス送信
     */
    case WAIT_CONNECT = 'wait_connect';

    //--------------------------------------------------------------------------
    // CONNECTキュー
    //--------------------------------------------------------------------------

    /**
     * @var string ポーリングしながらレスポンス受信
     */
    case WAIT_CONNECT_RESPONSE_RECV = 'wait_connect_response_recv';
}
