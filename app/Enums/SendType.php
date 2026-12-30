<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;

/**
 * 送信時のデータタイプ定義
 */
enum SendType {
    case STREAM_BIDI;
    case STREAM_UNI;
    case DATAGRAM;
}
