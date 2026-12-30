<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use Closure;
use RuntimeException;

use App\Enums\FramingType;
use App\UnitParameter\ParameterForWebtransport;


/**
 * 受信データのフレーミング処理
 */
trait HasProtocolFramer
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var Closure 選択されたフレーミング実行ポインタ
     */
    private Closure $recv_framer_executor;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * サーバー起動時に外側から強制実行される初期化
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    public final function initializeFramer(ParameterForWebtransport $p_param): void
    {
        $framing_type = $p_param->framing['type'];

        if($framing_type === FramingType::JSON)
        {
            $this->recv_framer_executor = $this->recvFramerJson(...);
        }
        else
        if($framing_type === FramingType::LENGTH_PREFIX)
        {
            $this->recv_framer_executor = $this->recvFramerLengthPrefix(...);
        }
        else
        if($framing_type === FramingType::RAW)
        {
            $this->recv_framer_executor = $this->recvFramerRaw(...);
        }
        else
        {
            $this->recv_framer_executor = $this->recvFramerRaw(...);
        }
    }

    /**
     * フレーミング処理の共通エントリーポイント
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param string                   &$p_buff 未処理データを保持するバッファ（参照渡し）
     * @return array 完成したメッセージの配列
     */
    public final function executeFramer(ParameterForWebtransport $p_param, string &$p_buff): array
    {
        $executor = $this->recv_framer_executor;
        return $executor($p_param, $p_buff);
    }

    /**
     * JSONフレーミング（ストリーム境界対応・高速ブレーススキャン方式）
     * 
     * 複数のJSON（{...}{...} や [...]）が連結された場合や、
     * 空白・インデントが含まれる場合でも正確なバイト長で切り出す。
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param string                   &$p_buff 未処理データを保持するバッファ（参照渡し）
     * @return array 完成したJSON文字列の配列
     */
    private function recvFramerJson(ParameterForWebtransport $p_param, string &$p_buff): array
    {
        $messages = [];

        while($p_buff !== '')
        {
            // 先頭の空白文字（スペース・タブ・改行）をスキップ
            $trimmed = ltrim($p_buff, " \t\r\n");
            if($trimmed === '')
            {
                $p_buff = '';
                break;
            }
            if($trimmed !== $p_buff)
            {
                $p_buff = $trimmed;
            }

            $buf_len = strlen($p_buff);
            $first   = $p_buff[0];

            // JSONのルートはオブジェクト('{')または配列('[')を前提とする
            if($first !== '{' && $first !== '[')
            {
                throw new RuntimeException('Invalid JSON framing start character.');
            }

            $depth     = 0;
            $in_string = false;
            $escaped   = false;
            $end_pos   = null;

            for($i = 0; $i < $buf_len; $i++)
            {
                $ch = $p_buff[$i];

                if($in_string)
                {
                    if($escaped)
                    {
                        $escaped = false;
                    }
                    else
                    if($ch === '\\')
                    {
                        $escaped = true;
                    }
                    else
                    if($ch === '"')
                    {
                        $in_string = false;
                    }
                    continue;
                }

                if($ch === '"')
                {
                    $in_string = true;
                }
                else
                if($ch === '{' || $ch === '[')
                {
                    $depth++;
                }
                else
                if($ch === '}' || $ch === ']')
                {
                    $depth--;
                    if($depth === 0)
                    {
                        $end_pos = $i;
                        break;
                    }
                    if($depth < 0)
                    {
                        throw new RuntimeException('Invalid JSON framing bracket depth.');
                    }
                }
            }

            // 終端の括弧がまだ届いていない（未完成）→ 次回受信に持ち越し
            if($end_pos === null)
            {
                break;
            }

            $frame_len = $end_pos + 1;
            $json_str  = substr($p_buff, 0, $frame_len);

            // 構文妥当性の最終検証
            json_decode($json_str, true);
            if(json_last_error() !== JSON_ERROR_NONE)
            {
                throw new RuntimeException('Malformed JSON payload detected: ' . json_last_error_msg());
            }

            $messages[] = $json_str;
            $p_buff = ($frame_len === $buf_len) ? '' : substr($p_buff, $frame_len);
        }

        return $messages;
    }

    /**
     * Length-Prefix フレーミング（アプリ層へはプレフィックスを除いたペイロードのみ返却）
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param string                   &$p_buff 未処理データを保持するバッファ（参照渡し）
     * @return array 完成したメッセージ（ペイロードのみの生データ）の配列
     */
    private function recvFramerLengthPrefix(ParameterForWebtransport $p_param, string &$p_buff): array
    {
        $messages = [];

        if($p_buff === '')
        {
            return $messages;
        }

        // 設定ファイルから prefix バイト数を取得
        $length_bytes = $p_param->framing['length_bytes']->value;

        // prefix の unpack フォーマットを取得（Enum の format() を使用）
        $fmt = $p_param->framing['length_bytes']->format();

        // 受信最大サイズ（プロパティが存在すれば参照、なければ無制限）
        $max_size = $this->recv_framing_max_size ?? null;

        while($p_buff !== '')
        {
            $buf_len = strlen($p_buff);

            // prefix がまだ届いていない
            if($buf_len < $length_bytes)
            {
                break;
            }

            // prefix を読み取る
            $unpacked = unpack($fmt, $p_buff);
            if($unpacked === false || !isset($unpacked[1]))
            {
                throw new RuntimeException('Failed to unpack length-prefix header.');
            }
            $msg_len = (int)$unpacked[1];

            if($msg_len < 0)
            {
                throw new RuntimeException('Negative length-prefix detected.');
            }

            $total_len = $length_bytes + $msg_len;

            // 最大フレームサイズ超過チェック（巨大サイズ指定によるメモリ枯渇攻撃防止）
            if($max_size !== null && $total_len > $max_size)
            {
                throw new RuntimeException("Length-prefix frame size ({$total_len}) exceeds limit ({$max_size}).");
            }

            // メッセージ本体がまだ届いていない
            if($buf_len < $total_len)
            {
                break;
            }

            // prefix を除いた payload のみを抽出してアプリ層へ渡す
            $messages[] = ($msg_len === 0) ? '' : substr($p_buff, 0, $total_len);

            // 消費した部分を削除
            $p_buff = ($total_len === $buf_len) ? '' : substr($p_buff, $total_len);
        }

        return $messages;
    }

    /**
     * RAWフレーミング（区切りなし・全データをそのまま返す）
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param string                   &$p_buff 未処理データを保持するバッファ（参照渡し）
     * @return array 完成したメッセージ（生データ）の配列
     */
    private function recvFramerRaw(ParameterForWebtransport $p_param, string &$p_buff): array
    {
        if($p_buff === '')
        {
            return [];
        }

        // RAWは区切りなし → バッファ全体を1メッセージとして扱う
        $msg = $p_buff;

        // バッファを空にする（全消費）
        $p_buff = '';

        // 配列で返す（統一仕様）
        return [$msg];
    }
}
