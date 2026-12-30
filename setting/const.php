<?php

use App\Enums\FramingType;
use App\Enums\LengthBytes;
use App\Enums\StreamType;

return [
    // ホスト名
    'host' => '127.0.0.1',

    // ポート番号
    'port' => 10000,

    // 接続制限数
    'limit_connection' => 100,

    // 周期インターバル時間（μs）
    'cycle_interval' => 10,

    // アライブチェックタイムアウト時間（s）
    'alive_interval' => 10,

    // SO_RCVBUF / SO_SNDBUF
    'os_buff_size' => [
        /** @var int OS送信バッファ */
        'send' => 4 * 1024 * 1024,   // 4MB
        /** @var int OS受信バッファ */
        'recv' => 4 * 1024 * 1024    // 4MB
    ],

    // internal recv size (readiness-model 用)
    'internal_recv_size' => 2048, // 2K（MTU + α）

    // internal max packets (件数上限)
    'internal_max_packets' => 64,

    // CIDレングス
    'cid_length' => [
        'server' => 20,
        'client' => 20
    ],

    // client use authority
    'authority' => 'localhost',

    // client use path header
    'path_header' => '/',

    // datagram / stream
    'packet_buff_size' => 2048, // 2K

    // framing max size
    'framing_max_size' => [
        'send' => 65536,    // 64K
        'recv' => 65536     // 64K
    ],

    // framing type info
    'framing' => [
        'type' => FramingType::JSON,
        'length_bytes' => LengthBytes::NONE,
        'methods' => [
            'serializer' => 'normal',
            'unserializer' => 'normal',
            'dispatcher' => 'normal'
        ],
    ],

    // ストリームIDが見つからなかった場合のストリームタイプのフォールバック
    //-サーバーサイドの場合は StreamType::SELF_UNI に丸められる
    'fallback_stream_type' => StreamType::SELF_BIDI,

    // ストリームIDが見つからなかった場合のストリーム自動生成機能
    //-true（生成する） or false（生成しない）
    'auto_create_stream' => true,
];
