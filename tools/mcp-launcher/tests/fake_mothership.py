"""Stands in for The Mothership's site in the launcher tests: /oauth/token and the library tool routes, on 127.0.0.1.

It runs in the test process, so a test scripts answers and reads what arrived directly. The tool routes answer as
LibraryToolController does: {"result": ...}, {"error": ...}, or a copy-out's bytes with X-Library-Result.
"""
import base64
import hashlib
import json
import os
import re
import threading
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CREDENTIALS = {"client_id": "client-1", "client_secret": "client-secret-1", "username": "agent@example.test", "password": "agent-password-1"}
ROUTE_PREFIX = "/api/v1/rest/library/tools/"
CHUNK_PREFIX = "/api/v1/rest/assets/upload/chunks/"
VECTORIZATION_ID = "00000000-0000-4000-8000-0000000000aa"


class FakeMothership:
    def __init__(self):
        self.lock = threading.Lock()
        self.grants = 0
        self.tokens = set()
        self.calls = []
        self.saved = []
        self.json_bodies = []
        self.scripts = {}
        self.refuse_grant = False
        self.fetch_bytes = b"PNG-out"
        self.corrupt_copy = False
        # Tool name -> how many of its next answers are cut short after the headers (the call itself is applied).
        self.cut_answers = {}
        # (tool, request_id) -> the first result of a save or vectorize, which a repeat replays.
        self.saves_by_request = {}
        self.elsewhere_hits = 0
        # Saves in parts (LibraryOperations::saveChunked): request_id -> the upload, and what reached the part routes.
        self.chunk_bytes = 8
        self.uploads = {}
        self.part_puts = []
        self.fail_parts = 0
        self.refuse_parts = False
        # How many polls a completed upload stays "assembling" before it is done.
        self.assembly_polls = 1
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), _Handler)
        self.server.daemon_threads = True
        self.server.fake = self
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    @property
    def url(self):
        return "http://127.0.0.1:%d" % self.server.server_address[1]

    def stop(self):
        self.server.shutdown()
        self.server.server_close()

    def issue(self):
        with self.lock:
            self.grants += 1
            token = "token-%d-%s" % (self.grants, os.urandom(6).hex())
            self.tokens.add(token)
        return token

    def script(self, tool, *answers):
        """Answers for the next calls to one tool, before its normal one: (status, body, headers), body a dict or bytes."""
        self.scripts.setdefault(tool, []).extend(answers)

    def next_script(self, tool):
        with self.lock:
            answers = self.scripts.get(tool)
            return answers.pop(0) if answers else None

    def upload_by_uuid(self, uuid):
        with self.lock:
            return next((upload for upload in self.uploads.values() if upload["uuid"] == uuid), None)

    def upload_status(self, upload):
        received = sorted(upload["parts"])
        return {"uuid": upload["uuid"], "state": upload["state"], "expected_bytes": upload["size"], "chunk_size": upload["chunk_size"],
                "chunk_count": upload["chunk_count"], "received_indices": received, "asset_id": None}

    def tool_calls(self, tool=None):
        return [call for call in self.calls if tool is None or call == tool]


class _Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *_arguments):
        pass

    def do_PUT(self):  # noqa: N802
        fake = self.server.fake
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        path = urllib.parse.urlsplit(self.path).path
        if not self._authorized(fake=fake):
            return self._json(status=401, payload={"message": "Unauthenticated."})
        uuid, _, index = path[len(CHUNK_PREFIX):].partition("/")
        upload = fake.upload_by_uuid(uuid)
        if upload is None or not index.isdigit():
            return self._json(status=404, payload={"success": False, "code": "upload_not_found", "message": "The upload was not found.", "retryable": False})
        index = int(index)
        with fake.lock:
            fake.part_puts.append(index)
            failing = fake.fail_parts > 0
            if failing:
                fake.fail_parts -= 1
        if fake.refuse_parts:
            return self._json(status=422, payload={"success": False, "code": "chunk_checksum_mismatch", "message": "The chunk checksum does not match.", "retryable": False})
        if failing:
            return self._json(status=507, payload={"success": False, "code": "chunk_storage_failed", "message": "The chunk could not be stored.", "retryable": True})
        start = index * upload["chunk_size"]
        expected = "bytes %d-%d/%d" % (start, start + len(body) - 1, upload["size"])
        if self.headers.get("Content-Range") != expected or self.headers.get("X-Chunk-SHA256") != hashlib.sha256(body).hexdigest():
            return self._json(status=422, payload={"success": False, "code": "invalid_chunk_range", "message": "The chunk range is invalid.", "retryable": False})
        upload["parts"][index] = body
        return self._json(status=200, payload={"success": True, "upload": fake.upload_status(upload)})

    def do_POST(self):  # noqa: N802
        fake = self.server.fake
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        path = urllib.parse.urlsplit(self.path).path
        if path.startswith(CHUNK_PREFIX) and path.endswith("/complete"):
            if not self._authorized(fake=fake):
                return self._json(status=401, payload={"message": "Unauthenticated."})
            upload = fake.upload_by_uuid(path[len(CHUNK_PREFIX):-len("/complete")])
            if upload is None:
                return self._json(status=404, payload={"success": False, "code": "upload_not_found", "message": "The upload was not found.", "retryable": False})
            if sorted(upload["parts"]) != list(range(upload["chunk_count"])):
                return self._json(status=422, payload={"success": False, "code": "upload_incomplete", "message": "Not all chunks have been received.", "retryable": False})
            upload["state"] = "queued"
            return self._json(status=202, payload={"success": True, "upload": fake.upload_status(upload)})
        if path == "/oauth/token":
            return self._grant(fake=fake, body=body)
        if path == "/elsewhere":
            fake.elsewhere_hits += 1
            return self._json(status=200, payload={"result": {"moved": True}})
        if not path.startswith(ROUTE_PREFIX):
            return self._json(status=404, payload={"message": "Not Found"})
        tool = path[len(ROUTE_PREFIX):]
        with fake.lock:
            fake.calls.append(tool)
        authorization = self.headers.get("Authorization", "")
        if not authorization.startswith("Bearer ") or authorization[7:] not in fake.tokens:
            return self._json(status=401, payload={"message": "Unauthenticated."})
        scripted = fake.next_script(tool=tool)
        if scripted is not None:
            status, payload, headers = (tuple(scripted) + ({},))[:3]
            return self._json(status=status, payload=payload, headers=headers)
        arguments, upload = self._arguments(body=body)
        if upload is None:
            fake.json_bodies.append(arguments)
        return self._tool(fake=fake, tool=tool, arguments=arguments, upload=upload)

    def _authorized(self, fake):
        authorization = self.headers.get("Authorization", "")
        return authorization.startswith("Bearer ") and authorization[7:] in fake.tokens

    def _grant(self, fake, body):
        form = dict(urllib.parse.parse_qsl(body.decode("utf-8")))
        if fake.refuse_grant:
            return self._json(status=400, payload={"error": "invalid_grant", "message": "The user credentials were incorrect."})
        expected = dict(CREDENTIALS, grant_type="password")
        if form != expected:
            return self._json(status=401, payload={"error": "invalid_client", "message": "Client authentication failed"})
        return self._json(status=200, payload={"token_type": "Bearer", "expires_in": 3600, "access_token": fake.issue()})

    def _arguments(self, body):
        """The JSON body, or the multipart fields arguments, upload and file, parsed as PHP's form parser reads them.
        The upload is (name, bytes): the name from the JSON field upload, else what PHP keeps of the file name."""
        kind = self.headers.get("Content-Type", "")
        if kind.startswith("application/json"):
            return json.loads(body.decode("utf-8") or "{}"), None
        if kind.startswith("application/x-www-form-urlencoded"):
            # A save in parts: the arguments and the file's name, size and sha256, and no file.
            form = dict(urllib.parse.parse_qsl(body.decode("utf-8")))
            return json.loads(form["arguments"]), ("chunked", json.loads(form["upload"]))
        boundary = kind.split("boundary=", 1)[1].strip('"').encode("ascii")
        arguments, meta, file_name, data_in = {}, {}, None, None
        for chunk in body.split(b"--" + boundary)[1:-1]:
            head, _, data = chunk[2:].partition(b"\r\n\r\n")
            data = data[:-2]
            disposition = head.decode("utf-8")
            name = _parameter(header=disposition, key="name")
            if name == "arguments":
                arguments = json.loads(data.decode("utf-8"))
            elif name == "upload":
                meta = json.loads(data.decode("utf-8"))
            elif name == "file":
                # PHP keeps only what follows the last / or \ of an upload's file name.
                file_name, data_in = re.split(r"[/\\]", _parameter(header=disposition, key="filename"))[-1], data
        if data_in is None:
            return arguments, None
        return arguments, (meta.get("name") or file_name, data_in)

    def _tool(self, fake, tool, arguments, upload):
        if tool == "save" and upload is not None and upload[0] == "chunked":
            return self._save_in_parts(fake=fake, arguments=arguments, meta=upload[1])
        if tool in ("save", "vectorize") and upload is not None:
            file_name, data = upload
            with fake.lock:
                fake.saved.append({"tool": tool, "name": file_name, "sha256": hashlib.sha256(data).hexdigest(), "size": len(data), "arguments": arguments})
            if tool == "vectorize":
                return self._replay(fake=fake, tool=tool, arguments=arguments, first={"id": VECTORIZATION_ID, "status": "queued", "kind": "one_off"})
            first = {"asset_id": 7 + len(fake.saves_by_request), "name": arguments.get("name", file_name), "sha256": hashlib.sha256(data).hexdigest()}
            return self._replay(fake=fake, tool=tool, arguments=arguments, first=first)
        if tool == "vectorize":
            return self._replay(fake=fake, tool=tool, arguments=arguments, first={"id": VECTORIZATION_ID, "status": "queued", "kind": "asset"})
        if tool == "save":
            return self._json(status=422, payload={"error": "Send the file at local_path with the call, as the multipart field file."})
        if tool == "fetch":
            return self._copy(fake=fake, name="render.png")
        if tool == "vectorization" and "format" in arguments:
            return self._copy(fake=fake, name="render-vectorized." + arguments["format"])
        if tool == "vectorization":
            return self._json(status=200, payload={"result": {"id": arguments.get("id"), "status": "completed", "kind": "asset"}})
        if tool == "search" and str(arguments.get("query", "")).startswith("sleep:"):
            time.sleep(float(arguments["query"].split(":")[1]))
        with fake.lock:
            cut = fake.cut_answers.get(tool, 0) > 0
            if cut:
                fake.cut_answers[tool] -= 1
        return self._json(status=200, payload={"result": {"folders": [{"id": 1, "name": "Renders"}], "next_after_id": None}}, cut=cut)

    def _save_in_parts(self, fake, arguments, meta):
        """As LibraryOperations::saveChunked: 202 with the upload's status until it is assembled, then the save."""
        key = ("save", arguments.get("request_id"))
        if key in fake.saves_by_request:
            return self._replay(fake=fake, tool="save", arguments=arguments, first=None)
        chunked = meta["chunked"]
        with fake.lock:
            upload = fake.uploads.get(arguments.get("request_id"))
            if upload is None:
                count = -(-chunked["size"] // fake.chunk_bytes)
                upload = {"uuid": "00000000-0000-4000-8000-%012d" % (len(fake.uploads) + 100), "state": "receiving", "size": chunked["size"],
                          "sha256": chunked["sha256"], "name": meta["name"], "chunk_size": fake.chunk_bytes, "chunk_count": count, "parts": {}, "polls": 0}
                fake.uploads[arguments.get("request_id")] = upload
        if upload["state"] == "queued":
            upload["polls"] += 1
            if upload["polls"] > fake.assembly_polls:
                upload["state"] = "completed"
            else:
                upload["state"] = "assembling"
                return self._json(status=202, payload={"upload": fake.upload_status(upload)})
        elif upload["state"] == "assembling":
            upload["state"] = "completed"
        if upload["state"] != "completed":
            return self._json(status=202, payload={"upload": fake.upload_status(upload)})
        data = b"".join(upload["parts"][index] for index in range(upload["chunk_count"]))
        digest = hashlib.sha256(data).hexdigest()
        if digest != upload["sha256"]:
            return self._json(status=422, payload={"error": "The assembled file does not match the sha256 that was sent."})
        with fake.lock:
            fake.saved.append({"tool": "save", "name": upload["name"], "sha256": digest, "size": len(data), "arguments": arguments, "parts": True})
        first = {"asset_id": 7 + len(fake.saves_by_request), "name": arguments.get("name", upload["name"]), "sha256": digest, "source_sha256": digest, "size": len(data)}
        return self._replay(fake=fake, tool="save", arguments=arguments, first=first)

    def _replay(self, fake, tool, arguments, first):
        """A save or vectorize: the first call with a request_id is applied once, a repeat answers that first result
        with replayed true. The answer is cut short while cut_answers asks for it."""
        with fake.lock:
            key = (tool, arguments.get("request_id"))
            if key in fake.saves_by_request:
                result = dict(fake.saves_by_request[key], replayed=True)
            else:
                fake.saves_by_request[key] = first
                result = dict(first, replayed=False)
            cut = fake.cut_answers.get(tool, 0) > 0
            if cut:
                fake.cut_answers[tool] -= 1
        return self._json(status=200, payload={"result": result}, cut=cut)

    def _copy(self, fake, name):
        data = fake.fetch_bytes
        sha256 = hashlib.sha256(data).hexdigest()
        result = {"path": None, "name": None, "sha256": sha256, "size": len(data), "asset_id": 7, "reused": None, "note": "This is your own copy."}
        header = base64.b64encode(json.dumps({"name": name, "sha256": sha256, "size": len(data), "result": result}).encode("utf-8")).decode("ascii")
        sent = bytearray(data)
        if fake.corrupt_copy and sent:
            sent[0] ^= 0xFF
        self.send_response(200)
        self.send_header("Content-Type", "application/octet-stream")
        self.send_header("Content-Length", str(len(sent)))
        self.send_header("X-Library-Result", header)
        self.end_headers()
        if fake.cut_answers.get("fetch", 0):
            fake.cut_answers["fetch"] -= 1
            sent = sent[:len(sent) // 2]
            self.close_connection = True
        try:
            self.wfile.write(bytes(sent))
        except OSError:
            pass  # The launcher reused an identical file and closed without reading.

    def _json(self, status, payload, headers=None, cut=False):
        data = payload if isinstance(payload, bytes) else json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "text/html" if isinstance(payload, bytes) else "application/json")
        self.send_header("Content-Length", str(len(data)))
        for key, value in (headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        if cut:
            # Half the promised body, then the connection drops.
            self.wfile.write(data[: len(data) // 2])
            self.close_connection = True
            return
        self.wfile.write(data)


def _parameter(header, key):
    """One quoted parameter of a Content-Disposition header, with PHP's backslash unescaping."""
    match = re.search(r';\s*%s="((?:[^"\\]|\\.)*)"' % re.escape(key), header)
    return re.sub(r"\\(.)", r"\1", match.group(1)) if match else None
