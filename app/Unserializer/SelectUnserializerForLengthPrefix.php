<?php
/**
 * アンシリアライザー専用のクラス
 * 
 */

namespace App\Unserializer;

use App\Enums\LengthBytes;


/**
 * メッセージアンシリアライズクラス
 *
 * "FramingType::LENGTH_PREFIX"タイプのアンシリアライズクラス
 *
 * 注意：
 *   - この形式では「prefix（payload のバイト長）」を読み取り、
 *     payload 部分のみを返します。
 *   - prefix のバイト数とフォーマットは LengthBytes の Enum定義 に依存します。
 *   - prefix が壊れている場合は例外が発生し、セッションは切断されます。
 *
 *   ★自由フォーマットを扱う場合の推奨：
 *     - normal() 以外のメソッド（例：customFormat() など）を定義し、
 *       execute() の戻り値を切り替えることで管理する方が安全です。
 *     - normal() は「標準的な prefix＋payload」のみを扱うことを推奨します。
 *
 * JSON形式とは異なり、Length-Prefix形式はデベロッパーが
 * 「データ長を意識して実装する必要がある」点に注意してください。
 */
class SelectUnserializerForLengthPrefix extends SelectUnserializer
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /** @var LengthBytes $length_bytes */
    private LengthBytes $length_bytes;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     *
     */
    public function __construct(LengthBytes $p_length_bytes)
    {
        $this->length_bytes = $p_length_bytes;
        return;
    }

    /**
     * アンシリアライズ処理（デフォルト）
     *
     * @param string $p_msg prefix＋payload のバイト列
     * @return string payload のバイト列
     */
    public function normal($p_msg)
    {
        // prefix のバイト数とフォーマットを取得
        $length_bytes = $this->length_bytes->value;
        $fmt = $this->length_bytes->format();

        // prefix を抽出
        $prefix_raw = substr($p_msg, 0, $length_bytes);

        // payload の長さを取得
        $msg_len = unpack($fmt, $prefix_raw)[1];

        // payload を抽出して返す
        return substr($p_msg, $length_bytes, $msg_len);
    }
}
