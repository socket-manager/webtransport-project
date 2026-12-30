<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;

/**
 * アプリ層へ渡すデータタイプ定義
 */
enum RecvType {
    case IGNORE;
    case STREAM;
    case STREAM_FIN;
    case STREAM_RESET;
    case DATAGRAM;
}
