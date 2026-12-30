<?php
/**
 * シリアライザー専用のクラス
 * 
 */

namespace App\Serializer;

use App\Enums\LengthBytes;


/**
 * メッセージシリアライズクラス
 *
 * "FramingType::LENGTH_PREFIX"タイプのシリアライズクラス
 *
 * 注意：
 *   - この形式では「payload のバイト長」を prefix として付与します。
 *   - prefix のバイト数とフォーマットは LengthBytes の Enum に依存します。
 *   - payload を自由フォーマットで構築する場合は、必ず「正しいバイト長」を計算してください。
 *   - prefix が誤っていると受信側で正常に復元できません。
 *
 *   ★自由フォーマットを扱う場合の推奨：
 *     - normal() 以外のメソッド（例：customFormat() など）を定義し、
 *       execute() の戻り値を切り替えることで管理する方が安全です。
 *     - normal() は「標準的な prefix＋payload」のみを扱うことを推奨します。
 *
 * JSON形式とは異なり、Length-Prefix形式はデベロッパーが
 * 「データ長を意識して実装する必要がある」点に注意してください。
 */
class SelectSerializerForLengthPrefix extends SelectSerializer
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
     * シリアライズ処理（デフォルト）
     *
     * @param mixed $p_msg メッセージ本体のデータ（payload）
     * @return string prefix＋payload のバイト列
     */
    protected function normal($p_msg)
    {
        // payload のバイト長
        $len = strlen($p_msg);

        // prefix のバイト数とフォーマットを取得
        $fmt = $this->length_bytes->format();

        // prefix を pack で生成
        $prefix = pack($fmt, $len);

        // prefix＋payload を返す
        return $prefix . $p_msg;
    }
}
