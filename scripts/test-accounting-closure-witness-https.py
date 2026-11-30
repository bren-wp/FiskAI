#!/usr/bin/env python3
"""Loopback TLS challenge regression with independent synthetic signing and TLS keys."""
import base64
import hashlib
import os
import subprocess
import importlib.util
import json
from pathlib import Path
import ssl
import tempfile
import threading
import urllib.error
import urllib.request

spec=importlib.util.spec_from_file_location("https_witness",Path(__file__).with_name("accounting-closure-witness-https.py"))
service=importlib.util.module_from_spec(spec);spec.loader.exec_module(service)
w=service.w
with tempfile.TemporaryDirectory() as work:
    root=Path(work);db=root/"witness.db";key=root/"sign.pem";tls=root/"tls.pem";cert=root/"cert.pem"
    key.write_bytes(w.openssl("genpkey","-algorithm","EC","-pkeyopt","ec_paramgen_curve:prime256v1"));key.chmod(0o600)
    w.openssl("req","-x509","-newkey","rsa:2048","-nodes","-days","1","-subj","/CN=localhost",
              "-addext","subjectAltName=DNS:localhost","-keyout",str(tls),"-out",str(cert))
    tls.chmod(0o600);w.init(db,key)
    subject="a1000000-0000-4000-8000-000000000001"
    events=[{"closedThrough":"2026-11-30","fiscalHead":"1"*64,"chartSha256":"2"*64}]
    def head(previous,event,position):
        return hashlib.sha256(("FISKAI-ACCOUNTING-CLOSURE-V1\n"+"|".join([subject,str(position),previous,event["closedThrough"],event["fiscalHead"],event["chartSha256"]])+"\n").encode()).hexdigest()
    first=head(w.ZERO,events[0],1)
    history={"protocol":"FISKAI-ACCOUNTING-CLOSURE-HISTORY-V1","subject":subject,"heads":[w.ZERO,first]}
    w.attest(db,key,raw=w.canonical(history))
    token="b"*64
    server=service.server(("127.0.0.1",0),db,key,subject,token,cert,tls)
    thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
    try:
        url=f"https://localhost:{server.server_port}/v1/latest"
        opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(cert))))
        def call(nonce,owner=subject,auth=token,status=200):
            req=urllib.request.Request(url,data=w.canonical({"subject":owner,"nonce":nonce}),
                  headers={"Authorization":"Bearer "+auth,"Content-Type":"application/json"})
            try:
                with opener.open(req,timeout=10) as response:
                    assert response.status==status
                    return json.loads(response.read())
            except urllib.error.HTTPError as error:
                assert error.code==status
        public=root/"public.pem";public.write_bytes(w.signing_public(key));sig=root/"sig.der"
        def verify(reply,nonce,head):
            statement=base64.b64decode(reply["statement"],validate=True)
            assert reply["nonce"]==nonce and json.loads(statement)["head"]==head
            sig.write_bytes(base64.b64decode(reply["signature"],validate=True))
            w.openssl("dgst","-sha256","-verify",str(public),"-signature",str(sig),data=b"FISKAI-ACCOUNTING-CLOSURE-FRESH-V1\n"+nonce.encode()+b"\n"+statement)
            return statement
        tokenfile=root/"token";tokenfile.write_bytes(bytes.fromhex(token));tokenfile.chmod(0o600)
        tls_pub=w.openssl("pkey","-in",str(tls),"-pubout","-outform","DER")
        tls_pin="sha256//"+base64.b64encode(hashlib.sha256(tls_pub).digest()).decode()
        env=dict(os.environ,FISKAI_ACCOUNTING_WITNESS_URL=url,FISKAI_ACCOUNTING_ANCHOR_PUBLIC_KEY_SHA256=hashlib.sha256(public.read_bytes()).hexdigest(),
                 FISKAI_ACCOUNTING_ANCHOR_PUBLIC_KEY=str(public),FISKAI_ACCOUNTING_WITNESS_TLS_SPKI=tls_pin,
                 FISKAI_ACCOUNTING_WITNESS_CA=str(cert),FISKAI_ACCOUNTING_WITNESS_CA_SHA256=hashlib.sha256(cert.read_bytes()).hexdigest(),
                 FISKAI_ACCOUNTING_WITNESS_TOKEN_FILE=str(tokenfile))
        fixture=Path(__file__).resolve().parents[1]/"server/tests/AccountingRemoteWitnessFixture.php"
        def php_check(events,expected=0,config=env):
            result=subprocess.run(["php",str(fixture),subject,json.dumps(events)],env=config,capture_output=True,timeout=20)
            assert result.returncode==expected,(result.returncode,result.stderr.decode())
        php_check(events)
        php_check(events,1,dict(env,FISKAI_ACCOUNTING_WITNESS_TLS_SPKI="sha256//"+base64.b64encode(bytes(32)).decode()))
        nonce="c"*64;reply=call(nonce);statement=verify(reply,nonce,first)
        try:
            w.openssl("dgst","-sha256","-verify",str(public),"-signature",str(sig),data=b"FISKAI-ACCOUNTING-CLOSURE-FRESH-V1\n"+b"d"*64+b"\n"+statement)
        except Exception:
            pass
        else:
            raise AssertionError("Replayed signature accepted")
        call(nonce,auth="0"*64,status=401)
        call(nonce,owner="a1000000-0000-4000-8000-000000000002",status=400)
        call("bad",status=400)
        events.append({"closedThrough":"2026-12-31","fiscalHead":"3"*64,"chartSha256":"2"*64})
        second=head(first,events[1],2)
        history["heads"].append(second);w.attest(db,key,raw=w.canonical(history))
        verify(call("d"*64),"d"*64,second)
        php_check(events)
        php_check(events[:1],2)
        print("Witness loopback HTTPS: fresh signature, replay rejection, authorization and updated head passed.")
    finally:
        server.shutdown();thread.join(timeout=10);server.server_close()
