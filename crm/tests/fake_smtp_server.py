import socket
import threading
import sys

HOST = '127.0.0.1'
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 1025

def handle_client(conn):
    try:
        conn.sendall(b'220 fake-smtp ready\r\n')
        while True:
            data = conn.recv(4096)
            if not data:
                break
            text = data.decode('utf-8', errors='replace').upper()
            if text.startswith('EHLO') or text.startswith('HELO'):
                conn.sendall(b'250-fake-smtp\r\n250 OK\r\n')
            elif text.startswith('MAIL FROM'):
                conn.sendall(b'250 OK\r\n')
            elif text.startswith('RCPT TO'):
                conn.sendall(b'250 OK\r\n')
            elif text.startswith('DATA'):
                conn.sendall(b'354 End data with <CR><LF>.<CR><LF>\r\n')
            elif text.strip() == '.':
                conn.sendall(b'250 OK\r\n')
            elif text.startswith('QUIT'):
                conn.sendall(b'221 Bye\r\n')
                break
            else:
                # Handle multi-line data ending with \r\n.\r\n
                if '\r\n.\r\n' in data.decode('utf-8', errors='replace'):
                    conn.sendall(b'250 OK\r\n')
                else:
                    conn.sendall(b'250 OK\r\n')
    except Exception:
        pass
    finally:
        conn.close()

def main():
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.bind((HOST, PORT))
    s.listen(5)
    print(f'fake SMTP listening on {HOST}:{PORT}', flush=True)
    while True:
        conn, addr = s.accept()
        t = threading.Thread(target=handle_client, args=(conn,), daemon=True)
        t.start()

if __name__ == '__main__':
    main()
