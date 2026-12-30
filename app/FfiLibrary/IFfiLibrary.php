<?php
/**
 * FFIライブラリ用のファイル
 * 
 */

namespace App\FfiLibrary;

use FFI;
use Closure;


/**
 * FFIライブラリ共通インタフェース
 */
interface IFfiLibrary
{
    /**
     * FFIインスタンスの取得
     * 
     * @return FFI FFIインスタンス
     */
    public function getFfi(): FFI;

    /**
     * 受信データを基にディスクリプタのキーを返すコールバックを取得
     * 
     * @return Closure ディスクリプタキー
     */
    public function getKeyResolveCallback(): Closure;
}
