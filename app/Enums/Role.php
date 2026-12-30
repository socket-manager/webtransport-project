<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;


/**
 * SERVER or CLIENT
 * 
 * ※ getTempBuff(['_role'])で取得可能
 */
enum Role {
    case SERVER;
    case CLIENT;
}
