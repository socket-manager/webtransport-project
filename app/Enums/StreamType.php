<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;


/**
 * ディスクリプタ内streamsのtype定義
 */
enum StreamType: string
{
    case REMOTE_BIDI    = 'remote_bidi';    // remote   → self 双方向
    case SELF_BIDI      = 'self_bidi';      // self     → remote 双方向
    case REMOTE_UNI     = 'remote_uni';     // remote   → server 単方向
    case SELF_UNI       = 'self_uni';       // self     → remote 単方向
    case AUTO           = 'auto';           // Typeの取得用

    /**
     * 基本的な使い方⇒StreamType::getType($sid, $role)
     */
    public static function getType(int $sid, Role $role): StreamType
    {
        $type_bits = $sid & 0x03;

        return match ($role) {
            Role::SERVER => match ($type_bits) {
                0 => StreamType::REMOTE_BIDI,
                1 => StreamType::SELF_BIDI,
                2 => StreamType::REMOTE_UNI,
                3 => StreamType::SELF_UNI,
            },
            Role::CLIENT => match ($type_bits) {
                0 => StreamType::SELF_BIDI,
                1 => StreamType::REMOTE_BIDI,
                2 => StreamType::SELF_UNI,
                3 => StreamType::REMOTE_UNI,
            },
        };
    }

    public function canSelfSend(): bool
    {
        return match($this) {
            self::REMOTE_UNI => false,
            default => true,
        };
    }
    public function canRemoteSend(): bool
    {
        return match($this) {
            self::SELF_UNI => false,
            default => true,
        };
    }
}
