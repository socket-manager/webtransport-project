<?php
/**
 * メイン処理クラスのファイル
 * 
 * モジュール管理クラスの実行
 */

namespace App\MainClass;

use SocketManager\Library\PureUdpManager;
use SocketManager\Library\FrameWork\Console;

use App\Enums\Role;
use App\FfiLibrary\FfiQuiche;
use App\InitClass\InitForWebTransport;
use App\TickUnits\TickUnits;
use App\ProtocolUnits\ProtocolForWebtransportEchoClient;
use App\CommandUnits\CommandForWebtransportEchoClient;
use App\UnitParameter\ParameterForWebtransport;


/**
 * メイン処理クラス
 * 
 * モジュール管理クラスの初期化と実行
 */
class MainForWebTransportEchoClient extends Console
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var string $identifer サーバー識別子
     */
    protected string $identifer = "app:webtransport-echo-client {payload?} {port?}";

    /**
     * @var string $description コマンド説明
     */
    protected string $description = 'WebTransportクライアント';

    /**
     * @var string $host ホスト名（リッスン用）
     */
    private string $host = '127.0.0.1';

    /**
     * @var int $port ポート番号（リッスン用）
     */
    private int $port = 10000;

    /**
     * @var int $port ローカルホスト
     */
    private string $local_host = '127.0.0.1';

    /**
     * @var int $cycle_interval 周期インターバル時間（μs）
     */
    private int $cycle_interval = 10;

    /**
     * @var int $alive_interval アライブチェックタイムアウト時間（s）
     */
    private int $alive_interval = 3600;

    /**
     * @var array $os_buff_size OSバッファサイズ
     */
    private array $os_buff_size = ['send' => 131072, 'recv' => 262144];

    /**
     * @var int $internal_recv_size 内部受信バッファサイズ
     */
    private int $internal_recv_size = 2048;

    /**
     * @var int $internal_max_packets パケット件数上限
     */
    private int $internal_max_packets = 64;

    /**
     * @var string $payload ペイロード
     */
    private string|array $payload;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * サーバー起動
     * 
     */
    public function exec()
    {
        //--------------------------------------------------------------------------
        // 設定値の反映
        //--------------------------------------------------------------------------

        // ホスト名の設定
        $this->host = config('const_echo_client.host', $this->host);

        // ポート番号の設定
        $this->port = config('const_echo_client.port', $this->port);

        // ローカルホストの設定
        $this->local_host = config('const_echo_client.local_host', $this->local_host);

        // 周期インターバルの設定
        $this->cycle_interval = config('const_echo_client.cycle_interval', $this->cycle_interval);

        // アライブチェックタイムアウト時間の設定
        $this->alive_interval = config('const_echo_client.alive_interval', $this->alive_interval);

        // OSバッファサイズ
        $this->os_buff_size = config('const_echo_client.os_buff_size', $this->os_buff_size);

        // 内部受信バッファサイズ
        $this->internal_recv_size = config('const_echo_client.internal_recv_size', $this->internal_recv_size);

        // パケット件数上限
        $this->internal_max_packets = config('const_echo_client.internal_max_packets', $this->internal_max_packets);

        // ペイロードの設定
        $this->payload = config('const_echo_client.payload');

        //--------------------------------------------------------------------------
        // 引数の反映
        //--------------------------------------------------------------------------

        // ペイロードの取得
        $payload = $this->getParameter('payload');
        if($payload !== null)
        {
            $this->payload = $payload;
        }

        // ポート番号の取得
        $port = $this->getParameter('port');
        if($port !== null)
        {
            $this->port = $port;
        }

        //--------------------------------------------------------------------------
        // FFI ライブラリの初期化
        //--------------------------------------------------------------------------

        // const_client.phpの設定ファイル
        $const_conf = config('const_echo_client');

        // ffi_library.phpの設定ファイル
        $ffi_conf = config('ffi_quiche');

        // FFI ライブラリインスタンスの取得
        $ffi_library = null;
        try
        {
            $ffi_library = new FfiQuiche(
                $const_conf['cid_length']['server'],
                $const_conf['packet_buff_size']
            );
        }
        catch(\Exception $e)
        {
            echo $e->getMessage();
            goto finish;
        }

        //--------------------------------------------------------------------------
        // モジュール管理クラスの初期化
        //--------------------------------------------------------------------------

        // モジュール管理クラスのインスタンス設定
        $manager = new PureUdpManager(
            null,
            null,
            null,
            $this->os_buff_size['send'],
            $this->os_buff_size['recv'],
            $this->internal_recv_size,
            $this->internal_max_packets
        );

        // キー抽出コールバックの登録
        $manager->setKeyResolveCallback($ffi_library->getKeyResolveCallback());

        // UNITパラメータの生成
        $unit_param = new ParameterForWebtransport($const_conf);

        /**
         * 初期化クラスの設定
         * 
         */
        $init = new InitForWebTransport(Role::CLIENT, $unit_param, $this->port, $ffi_library->getEmergencyShutdownClientCallback(), $const_conf['framing']);
        $manager->initManager($init);

        /**
         * TICK UNITの設定
         * 
         */
        $tick_units = new TickUnits($ffi_library);
        $manager->setTickUnits($tick_units->getUnitList());

        /**
         * プロトコルUNITの設定
         * 
         */
        $protocol = new ProtocolForWebtransportEchoClient($unit_param, $ffi_library, $const_conf, $ffi_conf, Role::CLIENT, $this->payload);
        $manager->setProtocolUnits($protocol);

        /**
         * コマンドUNITの設定
         * 
         */
        $command = new CommandForWebtransportEchoClient();
        $manager->setCommandUnits($command);

        //--------------------------------------------------------------------------
        // 接続開始
        //--------------------------------------------------------------------------

        $rid = $manager->connect($this->host, $this->port, $this->local_host);
        if($rid === false)
        {
            goto finish;   // 接続失敗
        }
        $ret = $manager->openSession($rid);
        if($ret === false)
        {
            goto finish;   // セッションオープン失敗
        }

        //--------------------------------------------------------------------------
        // ノンブロッキングループ
        //--------------------------------------------------------------------------

        while(true)
        {
            // 周期ドリブン
            $ret = $manager->cycleDriven($this->cycle_interval, $this->alive_interval);
            if($ret === false)
            {
                goto finish;
            }
        }

finish:
        // 全接続クローズ
        $manager->shutdownAll();
    }
}
