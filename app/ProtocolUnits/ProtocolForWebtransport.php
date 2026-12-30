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
use App\FfiLibrary\FfiQuiche;
use App\Traits\HasNetworkByteOrderOptimized;
use App\Traits\HasQuicheDatasPinned;
use App\Traits\HasProtocolFramer;
use App\Traits\HasProtocolAcceptQueue;
use App\Traits\HasProtocolRecvQueue;
use App\Traits\HasProtocolSendQueue;
use App\Traits\HasProtocolCloseQueue;
use App\Traits\HasProtocolAliveQueue;
use App\UnitParameter\ParameterForWebtransport;
use App\ProtocolUnits\ProtocolForWebtransportQueueEnum;

/**
 * プロトコルUNIT登録クラス
 * 
 * IEntryUnitsインタフェースをインプリメントする
 */
class ProtocolForWebtransport implements IEntryUnits
{
    use HasNetworkByteOrderOptimized;
    use HasQuicheDatasPinned;
    use HasProtocolFramer;
    use HasProtocolAcceptQueue;
    use HasProtocolRecvQueue;
    use HasProtocolSendQueue;
    use HasProtocolCloseQueue;
    use HasProtocolAliveQueue;

    //--------------------------------------------------------------------------
    // 定数
    //--------------------------------------------------------------------------

    /**
     * @var array const QUEUE_LIST キュー名のリスト
     */
    protected const QUEUE_LIST = [
        ProtocolForWebtransportQueueEnum::ACCEPT->value,	// アクセプトを処理するキュー
        ProtocolForWebtransportQueueEnum::RECV->value,		// 受信処理のキュー
        ProtocolForWebtransportQueueEnum::SEND->value,		// 送信処理のキュー
        ProtocolForWebtransportQueueEnum::CLOSE->value,	// 切断処理のキュー
        ProtocolForWebtransportQueueEnum::ALIVE->value		// アライブチェック処理のキュー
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


    //--------------------------------------------------------------------------
    // メソッド
    //--------------------------------------------------------------------------

    /**
     * コンストラクタ
     * 
     */
    public function __construct(ParameterForWebtransport $p_param, FfiQuiche $p_ffi_library, array $p_const_conf, array $p_ffi_conf, Role $p_role)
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

        if($p_que === ProtocolForWebtransportQueueEnum::ACCEPT->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->acceptRecvPrepareInitial(...)
            ];
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::WAIT_ESTABLISHED_CHECK->value,
                'unit' => $this->acceptWaitEstablishedCheck(...)
            ];
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::WAIT_CONNECT->value,
                'unit' => $this->acceptWaitConnect(...)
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
        else
        if($p_que === ProtocolForWebtransportQueueEnum::ALIVE->value)
        {
            $ret[] = [
                'status' => ProtocolForWebtransportStatusEnum::START->value,
                'unit' => $this->aliveStart(...)
            ];
        }

        return $ret;
    }

}
