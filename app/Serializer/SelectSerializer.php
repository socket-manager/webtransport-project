<?php
/**
 * シリアライザー専用のクラス
 * 
 */

namespace App\Serializer;

use App\Traits\HasDynamicSelector;


/**
 * シリアライザー専用の基底クラス
 * 
 * FramingTypeごとのシリアライズクラスの基底クラス
 */
abstract class SelectSerializer
{
    use HasDynamicSelector;

    // シリアライザー特有の共通処理やプロパティ
}
