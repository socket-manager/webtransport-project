<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;


/**
 * ディスクリプタのstreams内state定義
 */
enum StreamState: string
{
    case OPEN = 'open';                 // stream初回受信時
    case REMOTE_CLOSED = 'remote_closed';
    case SELF_CLOSED = 'self_closed';
    case CLOSED = 'closed';             // finフラグ受信時
}
