<?php
/**
 * ステータスUNIT登録クラスのファイル
 * 
 * モジュール管理クラスのsetProtocolUnitsメソッドへ引き渡されるクラスのファイル
 */

namespace App\ProtocolUnits;

use Closure;
use FFI;
use SplQueue;

use SocketManager\Library\IEntryUnits;

use App\Enums\Role;
use App\Enums\SendType;
use App\FfiLibrary\FfiQuiche;
use App\Traits\HasNetworkByteOrderOptimized;
use App\Traits\HasQuicheDatasPinned;
use App\Traits\HasProtocolFramer;
use App\Traits\HasProtocolConnectQueueEchoClient;
use App\Traits\HasProtocolRecvQueue;
use App\Traits\HasProtocolSendQueue;
use App\Traits\HasProtocolCloseQueue;
use App\UnitParameter\ParameterForWebtransport;
use App\ProtocolUnits\ProtocolForWebtransportQueueEnum;

/**
 * プロトコルUNIT登録クラス
 * 
 * WebTransportエコークライアント
 */
class ProtocolForWebtransportEchoClient implements IEntryUnits
{
    use HasNetworkByteOrderOptimized;
    use HasQuicheDatasPinned;
    use HasProtocolFramer;
    use HasProtocolConnectQueueEchoClient;
    use HasProtocolRecvQueue;
    use HasProtocolSendQueue;
    use HasProtocolCloseQueue;

    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    /**
     * @var array const QUEUE_LIST キュー名のリスト
     */
    protected const QUEUE_LIST = [
        ProtocolForWebtransportQueueEnum::CONNECT->value,	// コネクションを処理するキュー
        ProtocolForWebtransportQueueEnum::RECV->value,		// 受信処理のキュー
        ProtocolForWebtransportQueueEnum::SEND->value,		// 送信処理のキュー
        ProtocolForWebtransportQueueEnum::CLOSE->value,	    // 切断処理のキュー
    ];


    //--------------------------------------------------------------------------
    // プロパティ
    //--------------------------------------------------------------------------

    /**
     * @var int $cid_length CIDレングス
     */
    private int $cid_length = 20;

    /**
     * @var bool $auto_create_stream ストリーム再利用時の自動生成有無
     */
    private bool $auto_create_stream;

    /**
     * @var Closure $resolve_quic_send_packet 送信パケットの抽出（CIDマイグレーションを含む）のコールバック
     */
    private Closure $resolve_quic_send_packet;

    /**
     * @var SendType $send_type 送信時のデータタイプ
     */
    private SendType $send_type;

    /**
     * @var string $payload ペイロード
     */
    private string|array $payload;


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     */
    public function __construct(ParameterForWebtransport $p_param, FfiQuiche $p_ffi_library, array $p_const_conf, array $p_ffi_conf, Role $p_role, string|array $p_payload)
    {
        $this->cid_length = $p_const_conf['cid_length']['server'] ?? 20;
        if($p_role::CLIENT)
        {
            $this->cid_length = $p_const_conf['cid_length']['client'] ?? 20;
        }

        // ストリーム再利用時の自動生成有無
        $this->auto_create_stream = $p_const_conf['auto_create_stream'] ?? true;

        // 送信パケットの抽出（CIDマイグレーションを含む）のコールバックを抽出
        $this->resolve_quic_send_packet = $p_ffi_library->getResolveQuicSendPacketCallback();

        $this->initializeQuicheDatas($p_ffi_library, $p_ffi_conf, $p_const_conf, $p_role);
        $this->initializeByteOrderSelector();
        $this->initializeFramer($p_param);

        $this->send_type = $p_const_conf['send_type'];
        $this->payload = $p_payload;
    }

    /**
     * 送信パケットの抽出（CIDマイグレーションを含む）
     * 
     * @param ParameterForWebtransport $p_param    共有基盤インスタンス
     * @param Role $p_role            SERVER or CLIENT
     * @param FFI $p_ffi              FFI インスタンス
     * @param mixed $p_conn           quiche 接続子
     * @param SplQueue $p_tx_queue    送信バッファ
     */
    private function resolveQuicSendPacket(ParameterForWebtransport $p_param, Role $p_role, FFI $p_ffi, $p_conn, SplQueue $p_tx_queue)
    {
        $executor = $this->resolve_quic_send_packet;
        $executor($p_param, $p_role, $p_ffi, $p_conn, $p_tx_queue);
    }

    /**
     * キューリストの取得
     * 
     * @return array キュー名のリスト
     */
    public function getQueueList(): array
    {
        return (array)static::QUEUE_LIST;
    }

    /**
     * ステータスUNITリストの取得
     * 
     * @param string $p_que キュー名
     * @return array キュー名に対応するUNITリスト
     */
    public function getUnitList(string $p_que): array
    {
        $ret = [];

        if($p_que === ProtocolForWebtransportQueueEnum::CONNECT->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->connectSendPrepareInitial(...)
            ];
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::WAIT_ESTABLISHED_CHECK->value,
                'unit' => $this->connectWaitEstablishedCheck(...)
            ];
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::WAIT_CONNECT_RESPONSE_RECV->value,
                'unit' => $this->connectWaitConnectResponseRecv(...)
            ];
        }
        else
        if($p_que === ProtocolForWebtransportQueueEnum::RECV->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->recvQuicRecv(...)
            ];
        }
        else
        if($p_que === ProtocolForWebtransportQueueEnum::SEND->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->sendQuicSend(...)
            ];
        }
        else
        if($p_que === ProtocolForWebtransportQueueEnum::CLOSE->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->closeStart(...)
            ];
        }

        return $ret;
    }

}
