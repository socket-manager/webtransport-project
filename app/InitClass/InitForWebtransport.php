<?php
/**
 * モジュール管理クラス初期化クラスのファイル
 * 
 * モジュール管理クラスのinitManagerメソッドへ引き渡される初期化クラスのファイル
 */

namespace App\InitClass;

use Closure;

use SocketManager\Library\IInitManager;
use SocketManager\Library\UnitParameter;

use App\Enums\Role;
use App\UnitParameter\ParameterForWebtransport;
use App\Serializer\SelectSerializerForJson;
use App\Serializer\SelectSerializerForLengthPrefix;
use App\Serializer\SelectSerializerForRaw;
use App\Unserializer\SelectUnserializerForJson;
use App\Unserializer\SelectUnserializerForLengthPrefix;
use App\Unserializer\SelectUnserializerForRaw;
use App\Dispatcher\SelectDispatcherForJson;
use App\Dispatcher\SelectDispatcherForLengthPrefix;
use App\Dispatcher\SelectDispatcherForRaw;
use App\Enums\FramingType;
use App\Enums\RecvType;
use App\Enums\StreamType;

/**
 * モジュール管理クラス初期化クラス
 * 
 * IInitManagerインタフェースをインプリメントする
 */
class InitForWebtransport implements IInitManager
{
    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var Role $role ロール
     */
    private Role $role;

    /**
     * @var ParameterForWebtransport $unit_param UNITパラメータインスタンス
     */
    private ParameterForWebtransport $unit_param;

    /**
     * @var SelectSerializerForJson|SelectSerializerForLengthPrefix|SelectSerializerForRaw $serializer シリアライザー
     * 
     * ※ 実行形式 ⇒ $serialized = $this->serializer->execute($msg);
     */
    private SelectSerializerForJson|SelectSerializerForLengthPrefix|SelectSerializerForRaw $serializer;

    /**
     * @var SelectUnserializerForJson|SelectUnserializerForLengthPrefix|SelectUnserializerForRaw $unserializer アンシリアライザー
     * 
     * ※ 実行形式 ⇒ $unserialized = $this->unserializer->execute($msg);
     */
    private SelectUnserializerForJson|SelectUnserializerForLengthPrefix|SelectUnserializerForRaw $unserializer;

    /**
     * @var SelectDispatcherForJson|SelectDispatcherForLengthPrefix|SelectDispatcherForRaw $dispatcher ディスパッチャー
     * 
     * ※ 実行形式 ⇒ $dispatched = $this->dispatcher->execute($msg);
     */
    private SelectDispatcherForJson|SelectDispatcherForLengthPrefix|SelectDispatcherForRaw $dispatcher;

    /**
     * @var ?int $port ポート番号
     */
    private ?int $port = null;

    /**
     * @var Closure $emergency_shutdown_callback 緊急停止コールバック
     */
    private Closure $emergency_shutdown_callback;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     * @param int $p_port ポート番号
     */
    public function __construct(Role $p_role, ParameterForWebtransport $p_param, int $p_port, Closure $p_emergency_shutdown_callback, ?array $p_conf_framing = null)
    {
        $this->role = $p_role;

        $this->unit_param = $p_param;

        $conf_framing = config('const.framing');
        if($p_conf_framing !== null)
        {
            $conf_framing = $p_conf_framing;
        }

        // シリアライザーの初期化
        $class_name = $conf_framing['type']->getSerializerClass();
        if($conf_framing['type'] === FramingType::LENGTH_PREFIX)
        {
            $this->serializer = new $class_name($conf_framing['length_bytes']);
        }
        else
        {
            $this->serializer = new $class_name;
        }
        $this->serializer->initialize($conf_framing['methods']['serializer']);

        // アンシリアライザーの初期化
        $class_name = $conf_framing['type']->getUnserializerClass();
        if($conf_framing['type'] === FramingType::LENGTH_PREFIX)
        {
            $this->unserializer = new $class_name($conf_framing['length_bytes']);
        }
        else
        {
            $this->unserializer = new $class_name;
        }
        $this->unserializer->initialize($conf_framing['methods']['unserializer']);

        // ディスパッチャの初期化
        $class_name = $conf_framing['type']->getDispatcherClass();
        $this->dispatcher = new $class_name;
        $this->dispatcher->initialize($conf_framing['methods']['dispatcher']);

        // ポート番号初期化
        $this->port = $p_port;

        // 緊急停止コールバック
        $this->emergency_shutdown_callback = $p_emergency_shutdown_callback;
    }

    /**
     * ログライター
     * 
     * @param string $p_level ログレベル
     * @param array $p_param ログパラメーター
     */
    private function logWriter(string $p_level, array $p_param): void
    {
        $filename = date('Ymd');
        $now = date('Y-m-d H:i:s');
        $log = $now." {$p_level} ".print_r($p_param, true)."\n";
        $role = ($this->role === Role::SERVER) ? 'SERVER': 'CLIENT';
        error_log($log, 3, "./logs/socket-manager/{$filename}_WEBTRANSPORT_{$role}_{$this->port}.log");
    }

    /**
     * ログライターの取得
     * 
     * nullを返す場合は無効化（但し、ライブラリ内部で出力されているエラーメッセージも出力されない）
     * 
     * @return mixed "function(string $p_level, array $p_param): void" or null（ログ出力なし）
     */
    public function getLogWriter()
    {
        return $this->logWriter(...);
    }

    /**
     * シリアライザー
     * 
     * @param mixed $p_data ペイロードデータ
     * @return mixed シリアライズ後データ
     */
    private function serializer($p_data)
    {
        $p_data['data'] = $this->serializer->execute($p_data['data']);
        return $p_data;
    }

    /**
     * シリアライザーの取得
     * 
     * nullを返す場合は無効化となる。
     * エラー発生時はUnitExceptionクラスで例外をスローして切断する。
     * 
     * @return mixed "function(mixed $p_data): mixed" or null（変更なし）
     */
    public function getSerializer()
    {
        return $this->serializer(...);
    }

    /**
     * アンシリアライザー
     * 
     * @param mixed $p_data ペイロードデータ
     * @return mixed アンシリアライズ後データ
     */
    private function unserializer($p_data)
    {
        $p_data['data'] = $this->unserializer->execute($p_data['data']);
        return $p_data;
    }

    /**
     * アンシリアライザーの取得
     * 
     * nullを返す場合は無効化となる。
     * エラー発生時はUnitExceptionクラスで例外をスローして切断する。
     * 
     * @return mixed "function(mixed $p_data): mixed" or null（変更なし）
     */
    public function getUnserializer()
    {
        return $this->unserializer(...);
    }

    /**
     * ディスパッチャー
     * 
     * @param ParameterForWebtransport $p_param UNITパラメータ
     * @param mixed $p_dat 受信データ
     * @return ?string コマンドUNITキュー名
     */
    private function dispatcher(ParameterForWebtransport $p_param, $p_dat): ?string
    {
        if($p_dat['type'] === RecvType::STREAM_FIN)
        {
            return null;
        }
        return $this->dispatcher->execute($p_dat['data']);
    }

    /**
     * コマンドディスパッチャーの取得
     * 
     * 受信データからコマンドを解析して返す
     * 
     * コマンドUNIT実行中に受信データが溜まっていた場合でもコマンドUNITの処理が完了するまで
     * 待ってから起動されるため処理競合の調停役を兼ねる
     * 
     * nullを返す場合は無効化となる。エラー発生時はUnitExceptionクラスで例外をスローして切断する。
     * 
     * @return mixed "function(SocketManagerParameter $p_param, mixed $p_dat): ?string" or null（変更なし）
     */
    public function getCommandDispatcher()
    {
        return $this->dispatcher(...);
    }

    /**
     * 緊急停止時のコールバックの取得
     * 
     * 例外等の緊急切断時に実行される。nullを返す場合は無効化となる。
     * 
     * @return mixed "function(SocketManagerParameter $p_param)"
     */
    public function getEmergencyCallback()
    {
        return $this->emergency_shutdown_callback;
    }

    /**
     * UNITパラメータインスタンスの取得
     * 
     * nullの場合はUnitParameterのインスタンスが適用される
     * 
     * @return ?UnitParameter UnitParameterクラスのインスタンス（※1）
     * @see:RETURN （※1）当該クラス、あるいは当該クラスを継承したクラスも指定可
     */
    public function getUnitParameter(): ?UnitParameter
    {
        return $this->unit_param;
    }
}
