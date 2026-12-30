<?php
/**
 * アンシリアライザー専用のクラス
 * 
 */

namespace App\Unserializer;


/**
 * メッセージアンシリアライズクラス
 *
 * "FramingType::JSON"タイプのアンシリアライズクラス
 *
 * 注意：
 *   - この形式では JSON 文字列をデコードし、配列（またはオブジェクト）として返します。
 *   - JSON は標準仕様であり、デベロッパーがデータ長やバイト構造を意識する必要はありません。
 *
 *   ★自由フォーマットを扱いたい場合の推奨：
 *     - JSON形式は「安全領域」であり、通常では normal() のみで十分です。
 *     - もし JSON を拡張した独自フォーマットを扱いたい場合は、
 *       normal() 以外のメソッド（例：customFormat() など）を定義し、
 *       execute() の戻り値を切り替えることで管理する方が安全です。
 *
 * JSON形式は Length-Prefix形式と異なり、
 * デベロッパーが「データ長を意識して実装する必要がない」点が特徴です。
 */
class SelectUnserializerForJson extends SelectUnserializer
{
    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * アンシリアライズ処理（デフォルト）
     *
     * @param string $p_msg JSON文字列
     * @return mixed JSONデコード後のデータ（配列 or オブジェクト）
     */
    public function normal($p_msg)
    {
        // JSON → 配列に変換（Unicodeはそのまま）
        return json_decode($p_msg, true);
    }
}
