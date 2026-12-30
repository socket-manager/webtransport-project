<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\ProtocolUnits;


/**
 * Quiche H3 Event Constants
 * 
 * ※ quicheの定義書から値を手動マッピング
 */
enum H3Event: int
{
    case HEADERS  = 0;  // HTTP/3 ヘッダを受信した（WebTransportセッション開始要求（CONNECT）の検証）
    case DATA     = 1;  // ストリームデータを受信した（双方向・単方向ストリーム経由のアプリケーションデータ受信）
    case FINISHED = 2;  // ストリームが正常終了（FIN）した（ストリームのクローズ処理のトリガー）
    case GOAWAY   = 3;  // サーバー/クライアントが終了要求（切断シーケンスの開始）
    case RESET    = 4;  // ストリームが強制リセットされた（ストリームの異常終了・破棄ハンドリング）
    case PRIORITY_UPDATE = 5;  // プライオリティ更新を受信した（優先度制御（必要に応じて処理））
}
