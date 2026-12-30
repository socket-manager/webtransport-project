<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;


/**
 * Length-Prefix形式のバイト指定
 * 
 * 設定ファイルとUnitParameterで使われる  
 */
enum LengthBytes: int
{
    case NONE = 0;  // 該当なし
    case ONE = 1;   // 1 byte
    case TWO = 2;   // 2 byte
    case FOUR = 4;  // 4 byte
    case EIGHT = 8; // 8 byte

    /**
     * フォーマット名の取得
     * 
     * @return string フォーマット名
     */
    public function format(): string
    {
        return match($this)
        {
            self::NONE => throw new \Exception("Invalid length_bytes"),
            self::ONE => 'C',   // uint8
            self::TWO => 'n',   // uint16 (big-endian)
            self::FOUR => 'N',  // uint32 (big-endian)
            self::EIGHT => 'J', // uint64 (PHP 7.0+)
        };
    }
}
