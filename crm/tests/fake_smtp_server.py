import socket
import threading
import sys
import time
import os

HOST = '127.0.0.1'
TIMEOUT = 10

# Usage: python fake_smtp_server.py <ready_file>
ready_file = sys.argv[1] if len(sys.argv) > 1 else None

def handle_client(conn):
    conn.settimeout(TIMEOUT)
    try:
        conn.sendall(b'220 fake-smtp ready\r\n')
        buf = b''
        in_data = False
        while True:
            try:
                data = conn.recv(4096)
            except socket.timeout:
                break
            if not data:
                break
            buf += data
            while b'\r\n' in buf:
                line, buf = buf.split(b'\r\n', 1)
                text = line.decode('utf-8', errors='replace').strip()
                upper = text.upper()
                if in_data:
                    if text == '.':
                        in_data = False
                        conn.sendall(b'250 OK\r\n')
                    continue
                if upper.startswith('EHLO') or upper.startswith('HELO'):
                    conn.sendall(b'250-fake-smtp\r\n250 OK\r\n')
                elif upper.startswith('MAIL FROM'):
                    conn.sendall(b'250 OK\r\n')
                elif upper.startswith('RCPT TO'):
                    conn.sendall(b'250 OK\r\n')
                elif upper.startswith('DATA'):
                    in_data = True
                    conn.sendall(b'354 End data with <CR><LF>.<CR><LF>\r\n')
                elif upper.startswith('QUIT'):
                    conn.sendall(b'221 Bye\r\n')
                    return
                else:
                    conn.sendall(b'250 OK\r\n')
            if in_data and b'\r\n.\r\n' in buf:
                in_data = False
                buf = buf.split(b'\r\n.\r\n', 1)[1] if b'\r\n.\r\n' in buf else buf
                conn.sendall(b'250 OK\r\n')
    except Exception:
        pass
    finally:
        try:
            conn.close()
        except Exception:
            pass

def main():
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    s.settimeout(TIMEOUT)
    s.bind((HOST, 0))
    port = s.getsockname()[1]
    s.listen(5)
    if ready_file:
        with open(ready_file, 'w') as f:
            f.write(str(port))
            f.flush()
            os.fsync(f.fileno())
    print(f'fake SMTP listening on {HOST}:{port}', flush=True)
    while True:
        try:
            conn, addr = s.accept()
        except socket.timeout:
            continue
        t = threading.Thread(target=handle_client, args=(conn,), daemon=True)
        t.start()

if __name__ == '__main__':
    main()