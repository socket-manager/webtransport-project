<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use Closure;


/**
 * 起動時解決型動的セレクター
 */
trait HasDynamicSelector
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /** @var Closure 実行ポインタ */
    private Closure $execution_handler;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * サーバー起動時に外側から強制実行される初期化
     * 
     * @param string $p_method セレクタークラスのメソッド名
     */
    public final function initialize(string $p_method = 'normal'): void
    {
        // 指定されたメソッドがクラス内に存在しない場合は、安全のために 'normal' にフォールバック
        if(!method_exists($this, $p_method))
        {
            $p_method = 'normal';
        }

        // ファーストクラスCallable
        $this->execution_handler = $this->$p_method(...);
    }

    /**
     * 共通エントリーポイント
     * 
     * @param mixed $p_msg ペイロード
     */
    public final function execute($p_msg)
    {
        $executor = $this->execution_handler;
        return $executor($p_msg);
    }

    /**
     * 標準実装（フォールバック先としてのデフォルト実装）
     * 
     * @param mixed $p_msg ペイロード
     */
    protected function normal($p_msg)
    {
        return $p_msg;
    }
}
