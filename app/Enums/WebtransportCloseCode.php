<?php
/**
 * 共通Enum定義
 * 
 */

namespace App\Enums;

/**
 * SOCKET-MANAGER WebTransport 切断コード
 *
 * QUIC Application Error Code として使用する。
 * コードは発生箇所ごとに一意とし、0x10刻みで割り当てる。
 */
enum WebtransportCloseCode: int
{
    //--------------------------------------------------------------------------
    // FFI (0x10000 - 0x10FFF)
    //--------------------------------------------------------------------------
    case FFI_QUIC_PACKET_SEND_FAILED = 0x10010;

    //--------------------------------------------------------------------------
    // ACCEPT (0x11000 - 0x11FFF)
    //--------------------------------------------------------------------------
    case ACCEPT_INITIAL_UDP_RECV_FAILED     = 0x11010;
    case ACCEPT_INITIAL_QUIC_RECV_FAILED    = 0x11020;
    case ACCEPT_HANDSHAKE_UDP_RECV_FAILED   = 0x11030;
    case ACCEPT_HANDSHAKE_QUIC_RECV_FAILED  = 0x11040;
    case ACCEPT_H3_INIT_FAILED              = 0x11050;
    case ACCEPT_CONNECT_UDP_RECV_FAILED     = 0x11060;
    case ACCEPT_CONNECT_QUIC_RECV_FAILED    = 0x11070;
    case ACCEPT_H3_RESPONSE_SEND_FAILED     = 0x11080;
    case ACCEPT_INVALID_CONNECT_REQUEST     = 0x11090;
    case ACCEPT_PREMATURE_CONNECT_FIN       = 0x110A0;

    //--------------------------------------------------------------------------
    // CONNECT (0x12000 - 0x12FFF)
    //--------------------------------------------------------------------------
    case CONNECT_HANDSHAKE_UDP_RECV_FAILED  = 0x12010;
    case CONNECT_HANDSHAKE_QUIC_RECV_FAILED = 0x12020;
    case CONNECT_H3_INIT_FAILED             = 0x12030;
    case CONNECT_REQUEST_SEND_FAILED        = 0x12040;
    case CONNECT_RESPONSE_UDP_RECV_FAILED   = 0x12050;
    case CONNECT_RESPONSE_QUIC_RECV_FAILED  = 0x12060;
    case CONNECT_RESPONSE_REJECTED          = 0x12070;
    case CONNECT_PREMATURE_RESPONSE_FIN     = 0x12080;

    //--------------------------------------------------------------------------
    // RECV (0x13000 - 0x13FFF)
    //--------------------------------------------------------------------------
    case RECV_UDP_FAILED                   = 0x13010;
    case RECV_QUIC_FAILED                  = 0x13020;
    case RECV_DATAGRAM_FAILED              = 0x13030;
    case RECV_DATAGRAM_INVALID_QUARTER_ID  = 0x13040;
    case RECV_DATAGRAM_SESSION_MISMATCH    = 0x13050;
    case RECV_DATAGRAM_BUFFER_OVERFLOW     = 0x13060;
    case RECV_DATAGRAM_FRAMING_FAILED      = 0x13070;
    case RECV_STREAM_INVALID_DIRECTION     = 0x13080;
    case RECV_STREAM_FAILED                = 0x13090;
    case RECV_STREAM_BUFFER_OVERFLOW       = 0x130A0;
    case RECV_STREAM_INCOMPLETE_SIGNAL     = 0x130B0;
    case RECV_STREAM_INVALID_SIGNAL        = 0x130C0;
    case RECV_STREAM_INCOMPLETE_SESSION_ID = 0x130D0;
    case RECV_STREAM_SESSION_MISMATCH      = 0x130E0;
    case RECV_STREAM_FRAMING_FAILED        = 0x130F0;
    case RECV_CAPSULE_FAILED               = 0x13100;
    case RECV_SESSION_STREAM_CLOSED        = 0x13110;
    case RECV_H3_GOAWAY                    = 0x13120;
    case RECV_H3_POLL_FAILED               = 0x13130;

    //--------------------------------------------------------------------------
    // SEND (0x14000 - 0x14FFF)
    //--------------------------------------------------------------------------
    case SEND_FRAMING_SIZE_EXCEEDED    = 0x14010;
    case SEND_DATAGRAM_SIZE_EXCEEDED   = 0x14020;
    case SEND_DATAGRAM_FAILED          = 0x14030;
    case SEND_STREAM_CREATION_FAILED   = 0x14040;
    case SEND_STREAM_INVALID_DIRECTION = 0x14050;
    case SEND_STREAM_SIZE_EXCEEDED     = 0x14060;
    case SEND_STREAM_FAILED            = 0x14070;

    /**
     * 標準切断理由句を取得
     */
    public function reason(): string
    {
        return match($this)
        {
            // FFI
            self::FFI_QUIC_PACKET_SEND_FAILED =>
                'QUIC packet generation failed',

            // ACCEPT
            self::ACCEPT_INITIAL_UDP_RECV_FAILED =>
                'UDP receive failed during initial accept',
            self::ACCEPT_INITIAL_QUIC_RECV_FAILED =>
                'QUIC receive failed during initial accept',
            self::ACCEPT_HANDSHAKE_UDP_RECV_FAILED =>
                'UDP receive failed during handshake',
            self::ACCEPT_HANDSHAKE_QUIC_RECV_FAILED =>
                'QUIC receive failed during handshake',
            self::ACCEPT_H3_INIT_FAILED =>
                'HTTP/3 connection initialization failed',
            self::ACCEPT_CONNECT_UDP_RECV_FAILED =>
                'UDP receive failed while awaiting CONNECT',
            self::ACCEPT_CONNECT_QUIC_RECV_FAILED =>
                'QUIC receive failed while awaiting CONNECT',
            self::ACCEPT_H3_RESPONSE_SEND_FAILED =>
                'HTTP/3 CONNECT response send failed',
            self::ACCEPT_INVALID_CONNECT_REQUEST =>
                'Invalid WebTransport CONNECT request',
            self::ACCEPT_PREMATURE_CONNECT_FIN =>
                'CONNECT stream finished before establishment',

            // CONNECT
            self::CONNECT_HANDSHAKE_UDP_RECV_FAILED =>
                'UDP receive failed during handshake',
            self::CONNECT_HANDSHAKE_QUIC_RECV_FAILED =>
                'QUIC receive failed during handshake',
            self::CONNECT_H3_INIT_FAILED =>
                'HTTP/3 connection initialization failed',
            self::CONNECT_REQUEST_SEND_FAILED =>
                'HTTP/3 CONNECT request send failed',
            self::CONNECT_RESPONSE_UDP_RECV_FAILED =>
                'UDP receive failed while awaiting CONNECT response',
            self::CONNECT_RESPONSE_QUIC_RECV_FAILED =>
                'QUIC receive failed while awaiting CONNECT response',
            self::CONNECT_RESPONSE_REJECTED =>
                'WebTransport CONNECT response rejected',
            self::CONNECT_PREMATURE_RESPONSE_FIN =>
                'CONNECT response stream finished prematurely',

            // RECV
            self::RECV_UDP_FAILED =>
                'UDP receive failed',
            self::RECV_QUIC_FAILED =>
                'QUIC packet receive failed',
            self::RECV_DATAGRAM_FAILED =>
                'QUIC datagram receive failed',
            self::RECV_DATAGRAM_INVALID_QUARTER_ID =>
                'Invalid datagram quarter stream ID',
            self::RECV_DATAGRAM_SESSION_MISMATCH =>
                'Datagram session ID mismatch',
            self::RECV_DATAGRAM_BUFFER_OVERFLOW =>
                'Datagram framing buffer overflow',
            self::RECV_DATAGRAM_FRAMING_FAILED =>
                'Datagram framing failed',
            self::RECV_STREAM_INVALID_DIRECTION =>
                'Received data on non-receivable stream',
            self::RECV_STREAM_FAILED =>
                'QUIC stream receive failed',
            self::RECV_STREAM_BUFFER_OVERFLOW =>
                'Stream framing buffer overflow',
            self::RECV_STREAM_INCOMPLETE_SIGNAL =>
                'Incomplete WebTransport stream signal',
            self::RECV_STREAM_INVALID_SIGNAL =>
                'Invalid WebTransport stream signal',
            self::RECV_STREAM_INCOMPLETE_SESSION_ID =>
                'Incomplete WebTransport stream session ID',
            self::RECV_STREAM_SESSION_MISMATCH =>
                'WebTransport stream session ID mismatch',
            self::RECV_STREAM_FRAMING_FAILED =>
                'Stream framing failed',
            self::RECV_CAPSULE_FAILED =>
                'WebTransport capsule receive failed',
            self::RECV_SESSION_STREAM_CLOSED =>
                'WebTransport session stream closed',
            self::RECV_H3_GOAWAY =>
                'HTTP/3 GOAWAY received',
            self::RECV_H3_POLL_FAILED =>
                'HTTP/3 event polling failed',

            // SEND
            self::SEND_FRAMING_SIZE_EXCEEDED =>
                'Send framing size limit exceeded',
            self::SEND_DATAGRAM_SIZE_EXCEEDED =>
                'Datagram payload exceeds buffer size',
            self::SEND_DATAGRAM_FAILED =>
                'QUIC datagram send failed',
            self::SEND_STREAM_CREATION_FAILED =>
                'Stream creation limit or state error',
            self::SEND_STREAM_INVALID_DIRECTION =>
                'Stream is not sendable',
            self::SEND_STREAM_SIZE_EXCEEDED =>
                'Stream payload exceeds buffer size',
            self::SEND_STREAM_FAILED =>
                'QUIC stream send failed or partial write',
        };
    }

    /**
     * close() に渡すパラメータを生成
     *
     * @param string|null $detail 追加のエラー情報
     * @return array{code: int, reason: string}
     */
    public function toCloseParameter(?string $detail = null): array
    {
        $reason = $this->reason();

        if($detail !== null && $detail !== '')
        {
            $reason .= ': ' . $detail;
        }

        return [
            'code'   => $this->value,
            'reason' => $reason,
        ];
    }
}
