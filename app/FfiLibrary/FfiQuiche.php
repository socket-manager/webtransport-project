<?php
/**
 * FFIライブラリ用のファイル
 * 
 */

namespace App\FfiLibrary;

use Exception;
use Closure;
use FFI;
use InvalidArgumentException;
use RuntimeException;
use SplQueue;
use Throwable;

use App\Enums\Role;
use App\Enums\WebtransportCloseCode;
use App\TickUnits\TickStatusEnum;
use App\Traits\HasNetworkByteOrderOptimized;
use App\UnitParameter\ParameterForWebtransport;


/**
 * FFIライブラリ用のクラス
 * 
 * IFfiLibraryを実装していればライブラリは差し替え可能
 */
class FfiQuiche implements IFfiLibrary
{
    use HasNetworkByteOrderOptimized;

    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    private const QUIC_VERSION = 0x00000001;

    // QUIC v1 仕様上の最大CID長（20バイト）およびリトライ/初期トークン最大想定長
    private const MAX_CID_LEN   = 20;
    private const MAX_TOKEN_LEN = 256;


    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    private FFI $ffi;

    // ブラウザ対応用（quiche_h3_config_set_additional_settings）が利用可能かどうかの判定フラグ
    private bool $has_h3_additional_settings = false;

    /**
     * @var int $cid_length CID長
     * 
     * ※ サーバー／クライアントの双方のquiche_header_infoで、それぞれ相手側のCID長を指定する
     */
    private int $cid_length;

    // --- アロケーションフリー quiche_header_info 用出力バッファ群 ---
    //- 利用関数
    //- quiche_header_info
    private mixed $hdr_version;
    private mixed $hdr_type;
    private mixed $hdr_scid;
    private mixed $hdr_scid_len;
    private mixed $hdr_dcid;
    private mixed $hdr_dcid_len;
    private mixed $hdr_token;
    private mixed $hdr_token_len;

    // --- アロケーションフリー CID イテレータ出力用ポインタバッファ ---
    //- 利用関数
    //- quiche_connection_id_iter_next
    private mixed $iter_cid_ptr;
    private mixed $iter_cid_len;

    // --- アロケーションフリーパケットバッファサイズ ---
    private int $packet_buff_size;

    // --- アロケーションフリーパケットバッファ ---
    //- 利用関数
    //- quiche_header_info, quiche_conn_send
    private mixed $packet_buff;

    // --- アロケーションフリー送信用永続データ領域（quiche_conn_send 出力用） ---
    //- 利用関数
    //- quiche_conn_send
    private mixed $send_info_reusable;

    // --- アロケーションフリー 予備 SCID 補充用永続データ領域 ---
    //- 利用関数
    //- quiche_conn_new_scid
    private mixed $new_scid_buf;
    private mixed $new_scid_token_buf;
    private mixed $new_scid_seq;

    // CIDローテーション変換テーブル
    private array $cid_table = [];


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     * @param int $p_cid_len CIDレングス
     * @param int $p_packet_buff_size パケットサイズ
     */
    public function __construct(int $p_cid_len, int $p_packet_buff_size)
    {
        $this->initializeByteOrderSelector();

        $base_path = __DIR__.'/lib/';
        $lib_path = '';
        if(PHP_OS_FAMILY === 'Windows')
        {
            $lib_path .= $base_path.'quiche.dll';
        }
        else
        if(PHP_OS_FAMILY === 'Linux')
        {
            $lib_path .= $base_path.'libquiche.so';
        }
        else
        {
            throw new Exception('Error Non Support OS');
        }
        $cdef_path = $base_path.'quiche_ffi_clean.h';

        // インクルードファイル取り込み
        $base_cdef = file_get_contents($cdef_path);
        $patch_cdef = "\nint quiche_h3_config_set_additional_settings("
                    . "quiche_h3_config *config, "
                    . "const uint64_t *ids, "
                    . "const uint64_t *values, "
                    . "size_t len);\n";

        try
        {
            // 1. まずブラウザ用パッチ関数を含めてロードを試行
            $this->ffi = FFI::cdef($base_cdef . $patch_cdef, $lib_path);
            $this->has_h3_additional_settings = true;
        }
        catch(\FFI\Exception $e)
        {
            // 2. 純正 quiche（パッチなし）の場合はシンボル解決エラーになるため純正定義のみで再ロード
            $this->ffi = FFI::cdef($base_cdef, $lib_path);
            $this->has_h3_additional_settings = false;
        }

        $this->cid_length = $p_cid_len;

        // --- quiche_header_info 用出力バッファ群（アンマネージド1座固定） ---
        $this->hdr_version   = $this->ffi->new("uint32_t", false);
        $this->hdr_type      = $this->ffi->new("uint8_t", false);
        $this->hdr_scid      = $this->ffi->new("uint8_t[" . self::MAX_CID_LEN . "]", false);
        $this->hdr_scid_len  = $this->ffi->new("size_t", false);
        $this->hdr_dcid      = $this->ffi->new("uint8_t[" . self::MAX_CID_LEN . "]", false);
        $this->hdr_dcid_len  = $this->ffi->new("size_t", false);
        $this->hdr_token     = $this->ffi->new("uint8_t[" . self::MAX_TOKEN_LEN . "]", false);
        $this->hdr_token_len = $this->ffi->new("size_t", false);

        if($this->hdr_version === null
        || $this->hdr_type === null
        || $this->hdr_scid === null
        || $this->hdr_scid_len === null
        || $this->hdr_dcid === null
        || $this->hdr_dcid_len === null
        || $this->hdr_token === null
        || $this->hdr_token_len === null)
        {
            throw new RuntimeException("Failed to allocate reusable header_info buffers.");
        }

        // --- CID イテレータ出力用バッファ（アンマネージド1座固定） ---
        $this->iter_cid_ptr = $this->ffi->new("const uint8_t *", false);
        $this->iter_cid_len = $this->ffi->new("size_t", false);
        if($this->iter_cid_ptr === null || $this->iter_cid_len === null)
        {
            throw new RuntimeException("Failed to allocate reusable cid iterator buffers.");
        }

        // --- アロケーションフリーパケットバッファ ---
        $this->packet_buff_size = $p_packet_buff_size;
        $this->packet_buff = $this->ffi->new("uint8_t[{$p_packet_buff_size}]", false);
        if($this->packet_buff === null)
        {
            throw new RuntimeException("Failed to allocate reusable packet_buff memory.");
        }

        // --- アロケーションフリー送信用永続データ領域 ---
        // quiche_conn_send が送信元・送信先・送信時刻(at)を書き出す出力用構造体
        $this->send_info_reusable = $this->ffi->new("quiche_send_info", false);
        if($this->send_info_reusable === null)
        {
            throw new RuntimeException("Failed to allocate reusable quiche_send_info memory.");
        }

        // --- アロケーションフリー 予備 SCID 補充用永続データ領域 ---
        // quiche_conn_new_scid の入力および出力用バッファ
        $this->new_scid_buf       = $this->ffi->new("uint8_t[{$p_cid_len}]", false);
        $this->new_scid_token_buf = $this->ffi->new("uint8_t[16]", false);
        $this->new_scid_seq       = $this->ffi->new("uint64_t", false);
        if($this->new_scid_buf === null
        || $this->new_scid_token_buf === null
        || $this->new_scid_seq === null)
        {
            throw new RuntimeException("Failed to allocate reusable new_scid buffers.");
        }
    }

    /**
     * FFIインスタンスの取得
     * 
     * @return FFI FFIインスタンス
     */
    public function getFfi(): FFI
    {
        return $this->ffi;
    }

    /**
     * フレームワーク設定を基に、サーバー/クライアント兼用の QUIC 設定オブジェクトを生成・初期化する
     * 
     * @param array $p_fw_config    フレームワークの設定ファイル（配列）
     * @param Role $p_role          ロール（SERVER or CLIENT）
     * @return mixed CData: quiche_config*
     */
    public function initializeFrameworkQuicConfig(array $p_fw_config, Role $p_role): mixed
    {
        // 新しい QUIC 設定オブジェクトの生成
        $config = $this->ffi->quiche_config_new(self::QUIC_VERSION);
        if($config === null)
        {
            throw new RuntimeException("Failed to initialize quiche_config.");
        }

        try
        {
            // --- ALPN（"h3"(HTTP/3) および "webtransport" の両方を許容）の設定 ---
            // "\x02h3" は 1バイトの長さプレフィックス(2) + "h3" のワイヤフォーマット

            $alpn = $p_fw_config['alpn'] ?? "\x02h3\x0cwebtransport";
            $alpn_len = strlen($alpn);
            $alpn_buf = $this->ffi->new("uint8_t[{$alpn_len}]");
            FFI::memcpy($alpn_buf, $alpn, $alpn_len);

            $rc_alpn = $this->ffi->quiche_config_set_application_protos($config, $alpn_buf, $alpn_len);
            if($rc_alpn < 0)
            {
                throw new RuntimeException("Failed to set application protos (ALPN). Error code: " . $rc_alpn);
            }

            // --- Datagram（不可信データ転送）の有効化 ---
            
            // WebTransportの仕様上必須
            $this->ffi->quiche_config_enable_dgram(
                $config,
                true,
                $p_fw_config['enable_dgram']['recv'] ?? 1024,
                $p_fw_config['enable_dgram']['send'] ?? 1024
            );

            // --- タイムアウト設定（ミリ秒指定） ---

            // 30秒間（デフォルト）無通信でタイムアウト
            $this->ffi->quiche_config_set_max_idle_timeout(
                $config,
                $p_fw_config['idle_timeout'] ?? 30000
            );
            
            // --- フロー制御（ウィンドウサイズ）の最適化 ---
            // 詰まりを防止し、ノンブロッキングループの性能を引き出すための推奨値（大容量バッファ）

            // コネクション全体: 約10MB
            $this->ffi->quiche_config_set_initial_max_data(
                $config,
                $p_fw_config['initial']['max_data'] ?? 10000000
            );

            // ローカル双方向ストリーム: 1MB
            $this->ffi->quiche_config_set_initial_max_stream_data_bidi_local(
                $config,
                $p_fw_config['initial']['max_stream_data']['bidi_local'] ?? 1000000
            );

            // リモート双方向ストリーム: 1MB
            $this->ffi->quiche_config_set_initial_max_stream_data_bidi_remote(
                $config,
                $p_fw_config['initial']['max_stream_data']['bidi_remote'] ?? 1000000
            );

            // 単方向ストリーム: 1MB
            $this->ffi->quiche_config_set_initial_max_stream_data_uni(
                $config,
                $p_fw_config['initial']['max_stream_data']['uni'] ?? 1000000
            );

            // --- 同時に開ける最大ストリーム数 ---

            $this->ffi->quiche_config_set_initial_max_streams_bidi(
                $config,
                $p_fw_config['initial']['max_streams']['bidi'] ?? 100
            );

            $this->ffi->quiche_config_set_initial_max_streams_uni(
                $config,
                $p_fw_config['initial']['max_streams']['uni'] ?? 100
            );

            // --- CIDリミッター制御 ---

            // アクティブCID上限を設定（デフォルト2）
            $this->ffi->quiche_config_set_active_connection_id_limit(
                $config,
                $p_fw_config['active_cid_limit'] ?? 2
            );

            // 【ロール別制御】検証フラグ・マイグレーション・証明書ロード
            if($p_role === Role::CLIENT)
            {
                // クライアントとして起動された場合は、開発中のオレオレ証明書を許可するため
                // 設定ファイルに明示された検証フラグ（デフォルトは無効化）を適用
                $verify_peer = $p_fw_config['client_verify_peer'] ?? false;
                $this->ffi->quiche_config_verify_peer($config, $verify_peer);
                
                // CIDローテーションを許容するため false に設定
                $this->ffi->quiche_config_set_disable_active_migration($config, false);
            }
            else
            {
                // サーバーとして起動された場合は、通常の接続を受け付けるため常に証明書検証は有効のままにする
                $this->ffi->quiche_config_verify_peer($config, true);
                
                // CIDローテーションを許容するため false に設定
                $this->ffi->quiche_config_set_disable_active_migration($config, false);

                // --- SSL/TLS 鍵ファイルのロード ---

                $cert_path = $p_fw_config['ssl_cert_path'] ?? null;
                $key_path  = $p_fw_config['ssl_key_path'] ?? null;

                if($cert_path === null || $key_path === null)
                {
                    throw new InvalidArgumentException("Server requires 'ssl_cert_path' and 'ssl_key_path' to be set.");
                }

                if(file_exists($cert_path) === false || file_exists($key_path) === false)
                {
                    throw new InvalidArgumentException("Configured SSL Certificate or Private Key file does not exist.");
                }

                $rc_cert = $this->ffi->quiche_config_load_cert_chain_from_pem_file($config, $cert_path);
                if($rc_cert < 0)
                {
                    throw new RuntimeException("Failed to load SSL/TLS certificate chain. Error code: " . $rc_cert);
                }

                $rc_key = $this->ffi->quiche_config_load_priv_key_from_pem_file($config, $key_path);
                if($rc_key < 0)
                {
                    throw new RuntimeException("Failed to load SSL/TLS private key. Error code: " . $rc_key);
                }
            }
        }
        catch(Throwable $p_e)
        {
            $this->ffi->quiche_config_free($config);
            throw $p_e;
        }

        return $config;
    }

    /**
     * WebTransport 対応の HTTP/3 設定オブジェクトを生成・初期化する
     * (サーバー/クライアント共通で使用可能)
     * 
     * @param array $p_fw_config       フレームワークの設定ファイル（配列）
     * @return mixed CData: quiche_h3_config* 
     */
    public function createWebtransportH3Config(array $p_fw_config): mixed
    {
        // 新しい H3 設定オブジェクトの生成 (アンマネージドモードで永続確保)
        $h3_config = $this->ffi->quiche_h3_config_new();
        if($h3_config === null)
        {
            throw new RuntimeException("Failed to initialize quiche_h3_config.");
        }

        try
        {
            // Extended CONNECT（WebTransport必須）を有効化
            $this->ffi->quiche_h3_config_enable_extended_connect($h3_config, true);

            // ヘッダサイズ制限
            $this->ffi->quiche_h3_config_set_max_field_section_size(
                $h3_config,
                $p_fw_config['max_field_section_size'] ?? 16384
            );

            // --- QPACK（ヘッダ圧縮プロトコル）設定 ---

            // 動的テーブル（カスタムヘッダ）に割り当てるメモリ容量
            $this->ffi->quiche_h3_config_set_qpack_max_table_capacity(
                $h3_config,
                $p_fw_config['qpack_max_table_capacity'] ?? 0
            );

            // 動的テーブル（カスタムヘッダ）の HoL ブロック許容件数
            $this->ffi->quiche_h3_config_set_qpack_blocked_streams(
                $h3_config,
                $p_fw_config['qpack_blocked_streams'] ?? 0
            );

            // SETTINGS_WEBTRANSPORT_MAX_SESSIONS (0x2b603742) = 1
            if($this->has_h3_additional_settings)
            {
                // SETTINGS_WEBTRANSPORT_MAX_SESSIONS (0x2b603742) = 1
                $ids_buf    = $this->ffi->new("uint64_t[1]");
                $values_buf = $this->ffi->new("uint64_t[1]");
                $ids_buf[0]    = 0x2b603742;
                $values_buf[0] = 1;

                $rc_wt = $this->ffi->quiche_h3_config_set_additional_settings(
                    $h3_config,
                    $ids_buf,
                    $values_buf,
                    1
                );
                if($rc_wt < 0)
                {
                    throw new RuntimeException("Failed to set WebTransport H3 additional settings. Error code: " . $rc_wt);
                }
            }
        }
        catch(Throwable $p_e)
        {
            // 万が一途中でエラーが起きた場合はC領域のメモリを解放して例外を再スロー
            $this->ffi->quiche_h3_config_free($h3_config);
            throw $p_e;
        }

        return $h3_config;
    }

    /**
     * 受信データを基にディスクリプタのキーを返す
     *
     * @param string $p_buf   受信データ
     * @param int $p_len      受信データ長
     * @param string $p_host  リモートホスト
     * @param int $p_port     リモートポート
     * @param array &$p_prop  ディスクリプタへ保存するユーザー領域
     * @return ?string ディスクリプタキー
     */
    private function keyResolveCallback(
        string $p_buf,
        int $p_len,
        string $p_host,
        int $p_port,
        array &$p_prop
    ): ?string
    {
        $ffi = $this->ffi;

        // 出力バッファの容量（入力兼出力引数）を毎回最大値にリセット
        $this->hdr_scid_len->cdata  = self::MAX_CID_LEN;
        $this->hdr_dcid_len->cdata  = self::MAX_CID_LEN;
        $this->hdr_token_len->cdata = self::MAX_TOKEN_LEN;

        // 受信パケットを一時的に uint8_t* バッファへコピー（ゼロアロケーション）
        if($p_len > $this->packet_buff_size)
        {
            return null;
        }
        FFI::memcpy($this->packet_buff, $p_buf, $p_len);

        // 直接メソッド呼び出し形式で呼び出し
        $rc = $ffi->quiche_header_info(
            $this->packet_buff,
            $p_len,
            $this->cid_length,
            FFI::addr($this->hdr_version),
            FFI::addr($this->hdr_type),
            $this->hdr_scid,
            FFI::addr($this->hdr_scid_len),
            $this->hdr_dcid,
            FFI::addr($this->hdr_dcid_len),
            $this->hdr_token,
            FFI::addr($this->hdr_token_len)
        );
        if($rc < 0)
        {
            return null;    // QUIC パケットではない、またはバッファ不足
        }

        // 生のバイナリ文字列として抽出
        $dcid_bytes = FFI::string($this->hdr_dcid, $this->hdr_dcid_len->cdata);
        $scid_bytes = FFI::string($this->hdr_scid, $this->hdr_scid_len->cdata);

        // デバッグや後続UNITでの利用のためにpropへ16進数およびパケットタイプを記録
        $p_prop['_quic']['type'] = $this->hdr_type->cdata;
        $p_prop['_quic']['dcid'] = bin2hex($dcid_bytes);
        $p_prop['_quic']['scid'] = bin2hex($scid_bytes);

        // 多対一テーブルからフレームワークの「真のCID（ディスクリプタキー）」をルックアップ
        // 未登録（新規接続）の場合は、今回届いた dcid(バイナリ) そのものをキーとして返す
        // ※未登録でもそのまま返せば、フレームワーク側で新規ディスクリプタが作成される
        $cid = '#' . $dcid_bytes;

        return $this->cid_table[$cid] ?? $cid;
    }

    /**
     * 受信データを基にディスクリプタのキーを返すコールバックを取得
     *
     * @return Closure キー取得コールバック
     */
    public function getKeyResolveCallback(): Closure
    {
        return $this->keyResolveCallback(...);
    }

    /**
     * 緊急停止コールバック（サーバーサイド）
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    private function emergencyShutdownServer(ParameterForWebtransport $p_param)
    {
        $tmp = $p_param->getTempBuff(['_quic', '_cid_table']);
        $conn = $tmp['_quic']['conn'] ?? null;
        $h3_conn = $tmp['_quic']['h3_conn'] ?? null;
        $cid_table = $tmp['_cid_table'] ?? [];

        // コネクションに紐づいているCIDを共有基盤のCIDテーブルから削除
        foreach($cid_table as $cid => $dummy)
        {
            unset($this->cid_table[$cid]);
        }

        if($h3_conn !== null)
        {
            $this->ffi->quiche_h3_conn_free($h3_conn);
        }
        if($conn !== null)
        {
            $this->ffi->quiche_conn_free($conn);
        }
    }

    /**
     * 緊急停止コールバック（サーバーサイド）を取得
     *
     * @return Closure 緊急停止コールバック（サーバーサイド）
     */
    public function getEmergencyShutdownServerCallback(): Closure
    {
        return $this->emergencyShutdownServer(...);
    }

    /**
     * 緊急停止コールバック（クライアントサイド）
     *
     * @param ParameterForWebtransport $p_param UNITパラメータ
     */
    private function emergencyShutdownClient(ParameterForWebtransport $p_param)
    {
        $tmp = $p_param->getTempBuff(['_quic', '_cid_table']);
        $conn = $tmp['_quic']['conn'] ?? null;
        $h3_conn = $tmp['_quic']['h3_conn'] ?? null;
        $cid_table = $tmp['_cid_table'] ?? [];

        // コネクションに紐づいているCIDを共有基盤のCIDテーブルから削除
        foreach($cid_table as $cid => $dummy)
        {
            unset($this->cid_table[$cid]);
        }

        if($h3_conn !== null)
        {
            $this->ffi->quiche_h3_conn_free($h3_conn);
        }
        if($conn !== null)
        {
            $this->ffi->quiche_conn_free($conn);
        }
    }

    /**
     * 緊急停止コールバック（クライアントサイド）を取得
     *
     * @return Closure 緊急停止コールバック（クライアントサイド）
     */
    public function getEmergencyShutdownClientCallback(): Closure
    {
        return $this->emergencyShutdownClient(...);
    }

    /**
     * 送信パケットの抽出（CIDマイグレーションを含む）
     *
     * @param ParameterForWebtransport $p_param    共有基盤インスタンス
     * @param Role $p_role            SERVER or CLIENT
     * @param FFI $p_ffi              FFI インスタンス
     * @param mixed $p_conn           CData: quiche_conn*
     * @param SplQueue $p_tx_queue    送信バッファ
     */
    private function resolveQuicSendPacket(ParameterForWebtransport $p_param, Role $p_role, FFI $p_ffi, mixed $p_conn, SplQueue $p_tx_queue)
    {
        // 相手が許容する active_connection_id_limit に達するまで予備 SCID を自動補充
        $seq_addr = FFI::addr($this->new_scid_seq);
        while($p_ffi->quiche_conn_scids_left($p_conn) > 0)
        {
            $new_scid_bin = random_bytes($this->cid_length);
            $token_bin    = random_bytes(16);

            FFI::memcpy($this->new_scid_buf, $new_scid_bin, $this->cid_length);
            FFI::memcpy($this->new_scid_token_buf, $token_bin, 16);

            $rc = $p_ffi->quiche_conn_new_scid(
                $p_conn,
                $this->new_scid_buf,
                $this->cid_length,
                $this->new_scid_token_buf,
                false,
                $seq_addr
            );
            if($rc < 0)
            {
                break;
            }
        }

        // QUIC パケット生成
        $exist_data = false;
        while(true)
        {
            $written = $p_ffi->quiche_conn_send(
                $p_conn,
                $this->packet_buff,
                $this->packet_buff_size,
                FFI::addr($this->send_info_reusable)
            );

            // 送信すべきパケットが尽きた
            if($written === -1) // QUICHE_ERR_DONE
            {
                break; // エラーではないので、静かにループを抜ける（スルー）
            }

            if($written < -1)   // 異常終了（深刻な内部エラー）
            {
                $p_param->close(WebtransportCloseCode::FFI_QUIC_PACKET_SEND_FAILED->toCloseParameter(), false);
                $p_param->throwBreak();
            }

            $exist_data = true;
            $p_tx_queue->enqueue([
                'data' => FFI::string($this->packet_buff, $written),
                'size' => $written,
            ]);
        }

        // 送信データがある場合
        if($exist_data)
        {
            // TICKキューのステータスをsend_flushへ設定
            $p_param->setTickStatus(TickStatusEnum::SEND_FLUSH->value);

            // アクティブなSCIDリストを同期
            $iter = $p_ffi->quiche_conn_source_ids($p_conn);
            if($iter === null)
            {
                return;
            }

            // ディスクリプタからCIDテーブルを取得
            $old_table = $p_param->getTempBuff(['_cid_table'])['_cid_table'] ?? [];

            // 抽出された全CIDを走査
            $new_table = [];
            $cid_org = $p_param->getConnectionId();
            try
            {
                $ptr_addr = FFI::addr($this->iter_cid_ptr);
                $len_addr = FFI::addr($this->iter_cid_len);
                while($p_ffi->quiche_connection_id_iter_next($iter, $ptr_addr, $len_addr))
                {
                    // CDataのバイト列を PHP の文字列（バイナリ）に変換
                    $cid_bytes = FFI::string($this->iter_cid_ptr, $this->iter_cid_len->cdata);

                    // CIDテーブルに新CIDを登録
                    $cid = '#' . $cid_bytes;
                    $this->cid_table[$cid] = $cid_org;

                    // ディスクリプタの新CIDテーブルへ登録
                    $new_table[$cid] = true;

                    // ディスクリプタの旧CIDテーブルからアクティブCIDエントリを削除
                    unset($old_table[$cid]);
                }
            }
            finally
            {
                // イテレータは必ず解放する（メモリリーク防止）
                $p_ffi->quiche_connection_id_iter_free($iter);
            }

            // 旧CIDを共有基盤のCIDテーブルから削除
            foreach($old_table as $old_cid => $dummy)
            {
                unset($this->cid_table[$old_cid]);
            }

            // ディスクリプタのCIDテーブルを更新
            $p_param->setTempBuff(['_cid_table' => $new_table]);
        }
    }

    /**
     * 送信パケットの抽出（CIDマイグレーションを含む）コールバックを取得
     *
     * @return Closure 送信パケットの抽出（CIDマイグレーションを含む）コールバック
     */
    public function getResolveQuicSendPacketCallback(): Closure
    {
        return $this->resolveQuicSendPacket(...);
    }
}
