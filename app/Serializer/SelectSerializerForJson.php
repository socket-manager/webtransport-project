<?php
/**
 * シリアライザー専用のクラス
 * 
 */

namespace App\Serializer;


/**
 * メッセージシリアライズクラス
 *
 * "FramingType::JSON"タイプのシリアライズクラス
 *
 * 注意：
 *   - この形式では JSON 文字列にエンコードし、JSON 文字列として返します。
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
class SelectSerializerForJson extends SelectSerializer
{
    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * シリアライズ処理（デフォルト）
     *
     * @param mixed $p_msg メッセージ本体のデータ（配列 or オブジェクト）
     * @return string JSON文字列
     */
    protected function normal($p_msg)
    {
        // JSONエンコード（Unicodeはそのまま）
        return json_encode($p_msg, JSON_UNESCAPED_UNICODE);
    }
}
