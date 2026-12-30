<?php
/**
 * 共通部品
 * 
 * Traitクラスのファイル
 */

namespace App\Traits;

use Closure;


/**
 * ネットワークバイトオーダー最適化共通部品
 */
trait HasNetworkByteOrderOptimized
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var Closure(int): int
     */
    private Closure $htons_executor;

    /**
     * @var Closure(string): int
     */
    private Closure $inet_addr_executor;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * サーバー起動時に外側から強制実行される初期化
     * 
     */
    protected function initializeByteOrderSelector(): void
    {
        $is_little = (pack('S', 1) === "\x01\x00");

        if($is_little)
        {
            $this->htons_executor     = $this->littleEndianHtons(...);
            $this->inet_addr_executor = $this->littleEndianInetAddr(...);
        }
        else
        {
            $this->htons_executor     = $this->bigEndianHtons(...);
            $this->inet_addr_executor = $this->bigEndianInetAddr(...);
        }
    }

    /**
     * リトルエンディアン対応済みのポート番号を返す
     * 
     * @param int $p_port ポート番号
     * @return int 変換後のポート番号
     */
    private function littleEndianHtons(int $p_port): int
    {
        return (($p_port & 0xff) << 8) | (($p_port & 0xff00) >> 8);
    }

    /**
     * リトルエンディアン対応済みのIPアドレスを返す
     * 
     * @param string $p_ip IPアドレス
     * @return int 変換後のIPアドレス
     */
    private function littleEndianInetAddr(string $p_ip): int
    {
        $long = ip2long($p_ip);

        if($long === false)
        {
            return -1;
        }
        else
        {
            $unpacked = unpack('L', pack('N', $long));
            return $unpacked[1];
        }
    }

    /**
     * ビッグエンディアン対応済みのIPアドレスを返す
     * 
     * @param int $p_port ポート番号
     * @return int 変換後のポート番号
     */
    private function bigEndianHtons(int $p_port): int
    {
        return $p_port;
    }

    /**
     * ビッグエンディアン対応済みのIPアドレスを返す
     * 
     * @param string $p_ip IPアドレス
     * @return int 変換後のIPアドレス
     */
    private function bigEndianInetAddr(string $p_ip): int
    {
        $long = ip2long($p_ip);

        if($long === false)
        {
            return -1;
        }
        else
        {
            return $long;
        }
    }

    /**
     * エンディアン対応済みのポート番号を返す
     * 
     * @param int $p_port ポート番号
     * @return int 変換後のポート番号
     */
    private function htons(int $p_port): int
    {
        $executor = $this->htons_executor;
        return $executor($p_port);
    }

    /**
     * エンディアン対応済みのIPアドレスを返す
     * 
     * @param string $p_ip IPアドレス
     * @return int 変換後のIPアドレス
     */
    private function inet_addr(string $p_ip): int
    {
        $executor = $this->inet_addr_executor;
        return $executor($p_ip);
    }
}
