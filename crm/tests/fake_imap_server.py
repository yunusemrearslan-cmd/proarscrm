#!/usr/bin/env python3
"""Minimal fake IMAP server for Proars CRM regression tests.

Serves INBOX (6 messages) and Sent (1 message) for read/parse tests, plus
INBOX60 (60 messages) and Sent60 (2 messages) for batch-limit and flag tests.
STORE updates the in-memory flags and writes the state to the temp folder.

Usage: python fake_imap_server.py [PORT]

If PORT is omitted or 0, the server binds a free port and prints it.
"""
import json
import os
import re
import socketserver
import sys
import tempfile


def msg(headers: str, body: bytes) -> bytes:
    return headers.encode("utf-8") + b"\r\n" + body


INBOX = [
    {
        "uid": 1,
        "seen": True,
        "raw": msg(
            "From: Ali <ali@example.com>\r\n"
            "To: bize@example.com\r\n"
            "Subject: =?UTF-8?B?T2t1bm11xZ8gbWFpbA==?=\r\n"
            "Date: Mon, 21 Dec 2026 09:00:00 +0300\r\n"
            "Message-ID: <read-1@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: text/html; charset=UTF-8\r\n"
            "\r\n",
            "<html><body><p>Okunmuş mailin gövdesi.</p></body></html>".encode("utf-8"),
        ),
    },
    {
        "uid": 2,
        "seen": False,
        "raw": msg(
            "From: Veli <veli@example.com>\r\n"
            "To: bize@example.com\r\n"
            "Subject: Okunmamis mail\r\n"
            "Date: Mon, 21 Dec 2026 10:00:00 +0300\r\n"
            "Message-ID: <unread-2@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: text/plain\r\n"
            "Content-Transfer-Encoding: 8bit\r\n"
            "\r\n",
            b"Okunmamis govde: \xfd\xf0\xfc\xfe\xe7",
        ),
    },
    {
        "uid": 3,
        "seen": True,
        "raw": msg(
            "From: Ayse <ayse@example.com>\r\n"
            "To: bize@example.com\r\n"
            "Subject: Bozuk charset\r\n"
            "Date: Mon, 21 Dec 2026 11:00:00 +0300\r\n"
            "Message-ID: <bad-charset-3@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: text/plain; charset=x-unknown-8bit\r\n"
            "\r\n",
            b"Bozuk charset govdesi: \xfd\xf0\xfc\xfe\xe7",
        ),
    },
    {
        "uid": 4,
            "seen": False,
            "raw": msg(
                "From: Can <can@example.com>\r\n"
                "To: bize@example.com\r\n"
                "Subject: Bozuk charsetten sonra gelen mail\r\n"
                "Date: Mon, 21 Dec 2026 12:00:00 +0300\r\n"
                "Message-ID: <after-bad-4@example.com>\r\n"
                "MIME-Version: 1.0\r\n"
                "Content-Type: text/plain; charset=UTF-8\r\n"
                "\r\n",
            "Bozuk mailden sonra gelen saglam mail.".encode("utf-8"),
        ),
    },
    {
        "uid": 5,
        "seen": False,
        "raw": (
            "From: Deniz <deniz@example.com>\r\n"
            "To: bize@example.com\r\n"
            "Subject: Bozuk dosya adi\r\n"
            "Date: Mon, 21 Dec 2026 13:00:00 +0300\r\n"
            "Message-ID: <poison-attachment-5@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: multipart/mixed; boundary=\"BOUND5\"\r\n"
            "\r\n"
            "--BOUND5\r\n"
            "Content-Type: text/plain; charset=UTF-8\r\n"
            "\r\n"
            "Eki bozuk mail.\r\n"
            "--BOUND5\r\n"
            "Content-Type: application/octet-stream\r\n"
            "Content-Transfer-Encoding: base64\r\n"
            "Content-Disposition: attachment; filename=\"fatura\xfd.txt\"\r\n"
            "\r\n"
            "ZWNr\r\n"
            "--BOUND5--\r\n"
        ).encode("latin-1"),
    },
    {
        "uid": 6,
        "seen": False,
        "raw": msg(
            "From: Ece <ece@example.com>\r\n"
            "To: bize@example.com\r\n"
            "Subject: Bozuk ekten sonra gelen mail\r\n"
            "Date: Mon, 21 Dec 2026 14:00:00 +0300\r\n"
            "Message-ID: <after-poison-6@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: text/plain; charset=UTF-8\r\n"
            "\r\n",
            "Bozuk ekli mailden sonra gelen saglam mail.".encode("utf-8"),
        ),
    },
]

SENT = [
    {
        "uid": 1,
        "seen": True,
        "raw": msg(
            "From: bize@example.com\r\n"
            "To: musteri@example.com\r\n"
            "Subject: Gonderilen mail\r\n"
            "Date: Mon, 21 Dec 2026 12:00:00 +0300\r\n"
            "Message-ID: <sent-1@example.com>\r\n"
            "MIME-Version: 1.0\r\n"
            "Content-Type: text/plain; charset=UTF-8\r\n"
            "\r\n",
            "Gönderilen mailin gövdesi.".encode("utf-8"),
        ),
    },
]

FOLDERS = {"INBOX": INBOX, "Sent": SENT}
FETCH_DELAY = float(os.environ.get("FAKE_IMAP_FETCH_DELAY", "0") or 0)


def plain_message(uid, subject, body, sent=False):
    sender, to = ('bize@example.com', 'musteri@example.com') if sent else ('QA <qa@example.com>', 'bize@example.com')
    return msg(
        "From: %s\r\n"
        "To: %s\r\n"
        "Subject: %s\r\n"
        "Date: Mon, 21 Dec 2026 %02d:%02d:00 +0300\r\n"
        "Message-ID: <%s-%d@example.com>\r\n"
        "MIME-Version: 1.0\r\n"
        "Content-Type: text/plain; charset=UTF-8\r\n"
        "\r\n" % (sender, to, subject, 9 + uid // 60, uid % 60, "bulk-sent" if sent else "bulk", uid),
        body.encode("utf-8"),
    )


BULK_ATTACHMENT = (
    "From: QA <qa@example.com>\r\n"
    "To: bize@example.com\r\n"
    "Subject: QA Inbox 5\r\n"
    "Date: Mon, 21 Dec 2026 09:05:00 +0300\r\n"
    "Message-ID: <bulk-5@example.com>\r\n"
    "MIME-Version: 1.0\r\n"
    "Content-Type: multipart/mixed; boundary=\"BULK5\"\r\n"
    "\r\n"
    "--BULK5\r\n"
    "Content-Type: text/plain; charset=UTF-8\r\n"
    "\r\n"
    "Eki olan mail.\r\n"
    "--BULK5\r\n"
    "Content-Type: application/octet-stream\r\n"
    "Content-Transfer-Encoding: base64\r\n"
    "Content-Disposition: attachment; filename=\"ek.bin\"\r\n"
    "\r\n"
    "ZWstdmVyaXNp\r\n"
    "--BULK5--\r\n"
).encode("utf-8")


def bulk_inbox():
    items = []
    for i in range(1, 61):
        raw = BULK_ATTACHMENT if i == 5 else plain_message(i, "QA Inbox %d" % i, "QA Inbox govdesi %d" % i)
        items.append({"uid": i, "seen": i == 3, "flagged": i == 7, "raw": raw})
    return items


def bulk_sent():
    return [
        {"uid": i, "seen": True, "raw": plain_message(i, "QA Sent %d" % i, "QA Sent govdesi %d" % i, sent=True)}
        for i in (1, 2)
    ]


FOLDERS["INBOX60"] = bulk_inbox()
FOLDERS["Sent60"] = bulk_sent()

STATE_FILE = ""


def write_state():
    if not STATE_FILE:
        return
    state = {
        name: {str(item["uid"]): {"seen": bool(item.get("seen")), "flagged": bool(item.get("flagged", False))} for item in items}
        for name, items in FOLDERS.items()
    }
    try:
        with open(STATE_FILE, "w", encoding="utf-8") as fh:
            json.dump(state, fh)
    except OSError:
        pass


def plain_message(uid, subject, body, sent=False):
    sender, to = ('bize@example.com', 'musteri@example.com') if sent else ('QA <qa@example.com>', 'bize@example.com')
    return msg(
        "From: %s\r\n"
        "To: %s\r\n"
        "Subject: %s\r\n"
        "Date: Mon, 21 Dec 2026 %02d:%02d:00 +0300\r\n"
        "Message-ID: <%s-%d@example.com>\r\n"
        "MIME-Version: 1.0\r\n"
        "Content-Type: text/plain; charset=UTF-8\r\n"
        "\r\n" % (sender, to, subject, 9 + uid // 60, uid % 60, "bulk-sent" if sent else "bulk", uid),
        body.encode("utf-8"),
    )


BULK_ATTACHMENT = (
    "From: QA <qa@example.com>\r\n"
    "To: bize@example.com\r\n"
    "Subject: QA Inbox 5\r\n"
    "Date: Mon, 21 Dec 2026 09:05:00 +0300\r\n"
    "Message-ID: <bulk-5@example.com>\r\n"
    "MIME-Version: 1.0\r\n"
    "Content-Type: multipart/mixed; boundary=\"BULK5\"\r\n"
    "\r\n"
    "--BULK5\r\n"
    "Content-Type: text/plain; charset=UTF-8\r\n"
    "\r\n"
    "Eki olan mail.\r\n"
    "--BULK5\r\n"
    "Content-Type: application/octet-stream\r\n"
    "Content-Transfer-Encoding: base64\r\n"
    "Content-Disposition: attachment; filename=\"ek.bin\"\r\n"
    "\r\n"
    "ZWstdmVyaXNp\r\n"
    "--BULK5--\r\n"
).encode("utf-8")


def bulk_inbox():
    items = []
    for i in range(1, 61):
        raw = BULK_ATTACHMENT if i == 5 else plain_message(i, "QA Inbox %d" % i, "QA Inbox govdesi %d" % i)
        items.append({"uid": i, "seen": i == 3, "flagged": i == 7, "raw": raw})
    return items


def bulk_sent():
    return [
        {"uid": i, "seen": True, "raw": plain_message(i, "QA Sent %d" % i, "QA Sent govdesi %d" % i, sent=True)}
        for i in (1, 2)
    ]


FOLDERS["INBOX60"] = bulk_inbox()
FOLDERS["Sent60"] = bulk_sent()

STATE_FILE = ""


def write_state():
    if not STATE_FILE:
        return
    state = {
        name: {str(item["uid"]): {"seen": bool(item.get("seen")), "flagged": bool(item.get("flagged", False))} for item in items}
        for name, items in FOLDERS.items()
    }
    try:
        with open(STATE_FILE, "w", encoding="utf-8") as fh:
            json.dump(state, fh)
    except OSError:
        pass


class Handler(socketserver.StreamRequestHandler):
    def send(self, data: bytes) -> None:
        self.wfile.write(data)
        self.wfile.flush()

    def messages(self, folder):
        return FOLDERS.get(folder, [])

    def flags(self, item):
        out = []
        if item.get("seen"):
            out.append("\\Seen")
        if item.get("flagged"):
            out.append("\\Flagged")
        return " ".join(out)

    def handle(self):
        self.send(b"* OK fake IMAP ready\r\n")
        while True:
            line = self.rfile.readline()
            if not line:
                return
            text = line.decode("utf-8", "replace").rstrip("\r\n")
            parts = text.split(" ", 2)
            tag = parts[0]
            command = parts[1].upper() if len(parts) > 1 else ""
            rest = parts[2] if len(parts) > 2 else ""

            if command == "LOGIN":
                self.send(f"{tag} OK LOGIN completed\r\n".encode())
                continue
            if command == "LOGOUT":
                self.send(b"* BYE\r\n")
                self.send(f"{tag} OK LOGOUT completed\r\n".encode())
                return
            if command == "CAPABILITY":
                self.send(b"* CAPABILITY IMAP4rev1\r\n")
                self.send(f"{tag} OK CAPABILITY completed\r\n".encode())
                continue
            if command == "SELECT":
                folder = rest.strip().strip('"')
                if folder not in FOLDERS:
                    self.send(f"{tag} NO mailbox not found\r\n".encode())
                    continue
                self._folder = folder
                items = self.messages(folder)
                self.send(b"* FLAGS (\\Seen \\Flagged \\Deleted)\r\n")
                self.send(f"* {len(items)} EXISTS\r\n".encode())
                self.send(b"* OK [UIDVALIDITY 1] UIDVALIDITY\r\n")
                self.send(f"{tag} OK [UIDVALIDITY 1] SELECT completed\r\n".encode())
                continue
            if command == "UID":
                sub = rest.split(" ", 1)
                subcmd = sub[0].upper() if sub else ""
                args = sub[1].strip() if len(sub) > 1 else ""
                if subcmd == "SEARCH":
                    low = 1
                    m = re.search(r"UID\s+(\d+):\*", args)
                    if m:
                        low = int(m.group(1))
                    uids = [i["uid"] for i in self.messages(self.folder) if i["uid"] >= low]
                    self.send(("* SEARCH" + "".join(f" {u}" for u in uids) + "\r\n").encode())
                    self.send(f"{tag} OK SEARCH completed\r\n".encode())
                    continue
                if subcmd == "FETCH":
                    if FETCH_DELAY > 0 and "BODY" in args.upper():
                        time.sleep(FETCH_DELAY)
                    m = re.match(r"([\d,:*]+)\s+\((.*)\)$", args)
                    if not m:
                        self.send(f"{tag} BAD FETCH syntax\r\n".encode())
                        continue
                    wanted = set()
                    for chunk in m.group(1).split(","):
                        if ":" in chunk:
                            a, b = chunk.split(":", 1)
                            a = 1 if a == "*" else int(a)
                            b = 999999 if b == "*" else int(b)
                            wanted.update(range(a, b + 1))
                        else:
                            wanted.add(int(chunk))
                    want_flags = "FLAGS" in m.group(2).upper()
                    for seq, item in enumerate(self.messages(self.folder), start=1):
                        if item["uid"] not in wanted:
                            continue
                        if want_flags:
                            fl = self.flags(item)
                            inner = f"UID {item['uid']} FLAGS ({fl})" if fl else f"UID {item['uid']} FLAGS ()"
                            self.send(f"* {seq} FETCH ({inner})\r\n".encode())
                        else:
                            raw = item["raw"]
                            head = f"* {seq} FETCH (UID {item['uid']} BODY[] {{{len(raw)}}}\r\n".encode()
                            self.send(head + raw + b"\r\n)\r\n")
                    self.send(f"{tag} OK FETCH completed\r\n".encode())
                    continue
                if subcmd == "STORE":
                    m = re.match(r"(\d+)\s+([+-])FLAGS\s+\(([^)]*)\)", args, re.I)
                    if m:
                        uid = int(m.group(1))
                        add = m.group(2) == "+"
                        names = {f.strip().lstrip("\\").upper() for f in m.group(3).split()}
                        for item in self.messages(self.folder):
                            if item["uid"] != uid:
                                continue
                            if "SEEN" in names:
                                item["seen"] = add
                            if "FLAGGED" in names:
                                item["flagged"] = add
                        write_state()
                    self.send(f"{tag} OK STORE completed\r\n".encode())
                    continue
            self.send(f"{tag} BAD unknown command\r\n".encode())

    @property
    def folder(self):
        return getattr(self, "_folder", "INBOX")

    @folder.setter
    def folder(self, value):
        self._folder = value


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


def exit_on_stdin_eof():
    try:
        sys.stdin.buffer.read()
    except Exception:
        pass
    os._exit(0)


if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 0
    with Server(("127.0.0.1", port), Handler) as server:
        port = server.server_address[1]
        tmp_dir = os.environ.get("CRM_TEST_TMP_DIR") or tempfile.gettempdir()
        STATE_FILE = os.path.join(tmp_dir, f"fake_imap_state_{port}.json")
        print(f"fake IMAP on 127.0.0.1:{port}", flush=True)
        server.serve_forever()
