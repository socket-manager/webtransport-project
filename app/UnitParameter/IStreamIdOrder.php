<?php
/**
 * ブロードキャスト用送信APIのinterfaceファイル
 * 
 */

namespace App\UnitParameter;


/**
 * ブロードキャスト用送信APIのinterface
 */
interface IStreamIdOrder
{
    public function reuse(int $p_sid, bool $p_fin = false): void;
    public function reuseNamed(string $p_nam, bool $p_fin = false): void;
    public function auto(bool $p_fin = false): void;
    public function createBidirectional(bool $p_fin = false): void;
    public function createBidirectionalNamed(string $p_nam, bool $p_fin = false): void;
    public function createUnidirectional(bool $p_fin = false): void;
    public function createUnidirectionalNamed(string $p_nam, bool $p_fin = false): void;
}
