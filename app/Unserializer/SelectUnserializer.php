<?php
/**
 * アンシリアライザー専用のクラス
 * 
 */

namespace App\Unserializer;

use App\Traits\HasDynamicSelector;


/**
 * アンシリアライザー専用の基底クラス
 * 
 * FramingTypeごとのアンシリアライズクラスの基底クラス
 */
abstract class SelectUnserializer
{
    use HasDynamicSelector;

    // アンシリアライザー特有の共通処理やプロパティ
}
