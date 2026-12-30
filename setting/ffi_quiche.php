<?php

return [
    'quiche_config' => [
        // ALPN
        'alpn' => "\x02h3\x0cwebtransport",

        // データグラム設定
        'enable_dgram' => [
            // 受信データグラムキューの最大数
            // →quiche_conn_recv～quiche_conn_dgram_recvまでのキュー
            'recv' => 64,
            // 送信データグラムキューの最大数
            // →quiche_conn_dgram_send～quiche_conn_sendまでのキュー
            'send' => 64,
        ],

        // タイムアウトなどの基本パラメータ（共通）
        'idle_timeout'  => 30000,   // 30s
        'ping_interval' => 10000,   // 10s

        // 各種初期値
        'initial' => [
            // コネクション全体サイズ
            'max_data' => 10000000, // 10MB
            'max_stream_data' => [
                // ローカル双方向ストリーム
                'bidi_local' => 1000000,    // 1MB
                // リモート双方向ストリーム
                'bidi_remote' => 1000000,   // 1MB
                // 単方向ストリーム
                'uni' => 1000000,   // 1MB
            ],
            // 同時に開ける最大ストリーム数
            'max_streams' => [
                'bidi' => 32,
                'uni' => 16,
            ],
        ],

        // サーバーが起動時に読み込むべき証明書の物理配置パス
        'ssl_cert_path' => __DIR__.'/certs/server.crt',
        'ssl_key_path'  => __DIR__.'/certs/server.key',

        // クライアント起動時に、オレオレ証明書の検証エラーを無視させるためのスイッチ
        'client_verify_peer' => false, 
    ],
    'h3_config' => [
        // ヘッダサイズ制限
        'max_field_section_size' => 16384,  // 16KB

        // --- QPACK（ヘッダ圧縮プロトコル）設定 ---

        // 動的テーブルに割り当てるメモリ容量を 0 バイトに制限する事で静的テーブルしか使わない事を宣言
        'qpack_max_table_capacity' => 0,

        // これを 0 にすることで、ストリーム間の依存による遅延（HoLブロッキング）を完全に排除
        'qpack_blocked_streams' => 0,
    ],
];
