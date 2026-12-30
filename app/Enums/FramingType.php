<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;

use App\Serializer\SelectSerializerForJson;
use App\Serializer\SelectSerializerForLengthPrefix;
use App\Serializer\SelectSerializerForRaw;
use App\Unserializer\SelectUnserializerForJson;
use App\Unserializer\SelectUnserializerForLengthPrefix;
use App\Unserializer\SelectUnserializerForRaw;
use App\Dispatcher\SelectDispatcherForJson;
use App\Dispatcher\SelectDispatcherForLengthPrefix;
use App\Dispatcher\SelectDispatcherForRaw;


/**
 * フレーミングタイプ
 * 
 * 設定ファイルとProtocolUnitsで使われる  
 * フレーミング処理コールバックを決定するために利用し、UNIT内では使わない
 */
enum FramingType: string 
{
    case JSON = 'json';                     // JSON形式
    case LENGTH_PREFIX = 'length-prefix';   // Length-Prefix形式
    case RAW = 'raw';                       // 生データ形式

    /**
     * シリアライザークラス名の取得
     */
    public function getSerializerClass(): string
    {
        return match($this) {
            self::JSON          => SelectSerializerForJson::class,
            self::LENGTH_PREFIX => SelectSerializerForLengthPrefix::class,
            self::RAW           => SelectSerializerForRaw::class,
        };
    }

    /**
     * アンシリアライザークラス名の取得
     */
    public function getUnserializerClass(): string
    {
        return match($this) {
            self::JSON          => SelectUnserializerForJson::class,
            self::LENGTH_PREFIX => SelectUnserializerForLengthPrefix::class,
            self::RAW           => SelectUnserializerForRaw::class,
        };
    }

    /**
     * ディスパッチャクラス名の取得
     */
    public function getDispatcherClass(): string
    {
        return match($this) {
            self::JSON          => SelectDispatcherForJson::class,
            self::LENGTH_PREFIX => SelectDispatcherForLengthPrefix::class,
            self::RAW           => SelectDispatcherForRaw::class,
        };
    }
}
