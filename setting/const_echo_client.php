<?php

use App\Enums\FramingType;
use App\Enums\LengthBytes;
use App\Enums\SendType;
use App\Enums\StreamType;
use App\Enums\Sendype;

return [

    /**
     * @var string ホスト名
     */
    'host' => '127.0.0.1',

    /**
     * @var int ポート番号
     */
    'port' => 10000,

    /**
     * @var int ローカルポート開始番号（耐久テスト用）
     */
    'local_host' => '127.0.0.1',

    /**
     * @var int 周期インターバル時間（μs）
     */
    'cycle_interval' => 10,

    /**
     * @var int アライブチェックタイムアウト時間（s）
     */
    'alive_interval' => 0,

    /**
     * @var array OS送受信バッファサイズ
     */
    'os_buff_size' => [
        /** @var int OS送信バッファ */
        'send' => 4 * 1024 * 1024,   // 4MB
        /** @var int OS受信バッファ */
        'recv' => 4 * 1024 * 1024    // 4MB
    ],

    /**
     * @var int 内部受信バッファサイズ
     */
    'internal_recv_size' => 2048, // 2K（MTU + α）

    /**
     * @var int パケット件数上限
     */
    'internal_max_packets' => 64,

    /**
     * @var int CIDレングス
     */
    'cid_length' => [
        'server' => 20,
        'client' => 20
    ],

    /**
     * @var string client use authority
     */
    'authority' => 'localhost',

    /**
     * @var string client use path header
     */
    'path_header' => '/',

    /**
     * @var int datagram / stream パケットサイズ
     */
    'packet_buff_size' => 2048, // 2K

    /**
     * @var array framing max size
     */
    'framing_max_size' => [
        'send' => 65536,    // 64K
        'recv' => 65536     // 64K
    ],

    /**
     * @var array framing type info
     */
    'framing' => [
        'type' => FramingType::RAW,
        'length_bytes' => LengthBytes::NONE,
        'methods' => [
            'serializer' => 'normal',
            'unserializer' => 'normal',
            'dispatcher' => 'echo'
        ],
    ],

    /**
     * @var StreamType ストリームIDが見つからなかった場合のストリームタイプのフォールバック
     */
    'fallback_stream_type' => StreamType::SELF_BIDI,

    /**
     * @var bool ストリームIDが見つからなかった場合のストリーム自動生成機能
     * 
     * ※ true（生成する） or false（生成しない）
     */
    'auto_create_stream' => true,

    /**
     * @var SendType 送信時のデータタイプ
     */
    'send_type' => SendType::STREAM_BIDI,

    /**
     * @var string ペイロード
     */
    'payload' => 'test data',
];
