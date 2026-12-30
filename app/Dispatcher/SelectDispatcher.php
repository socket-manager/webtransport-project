<?php
/**
 * ディスパッチャー専用のクラス
 * 
 */

namespace App\Dispatcher;

use App\Traits\HasDynamicSelector;


/**
 * コマンドディスパッチャー専用の基底クラス
 * 
 * FramingTypeごとのコマンドディスパッチャークラスの基底クラス
 */
abstract class SelectDispatcher
{
    use HasDynamicSelector;

    // コマンドディスパッチャー特有の共通処理やプロパティ
}
