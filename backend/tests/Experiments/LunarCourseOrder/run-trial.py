from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib import request, parse, error
import hashlib, hmac, json, os, socket, subprocess, time, uuid
ROOT = Path(__file__).resolve().parent
os.chdir(ROOT)
import tempfile
env = os.environ.copy()
workspace = tempfile.TemporaryDirectory()
artifacts = Path(workspace.name)
def php(*args):
    p = subprocess.run(['php', *map(str,args)], env=env, text=True, capture_output=True)
    if p.returncode: raise RuntimeError(p.stdout+p.stderr)
    try: return json.loads(p.stdout)
    except ValueError: raise RuntimeError(p.stdout+p.stderr)
def sign(data):
    return hmac.new(b'only-for-local-fixtures', data, hashlib.sha256).hexdigest()
def save(path, value):
    path.write_text(json.dumps(value), encoding='utf-8')
def port():
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        return s.getsockname()[1]
def scenario(first):
    folder = artifacts/uuid.uuid4().hex
    folder.mkdir(parents=True)
    order=php('checkout.php')
    evidence={'merchantOrderId':order['reference'], 'currency':'EGP','amount':'240.00','transactionId':'trial-'+order['reference'],'paymentStatus':'CAPTURED'}
    def provider(**overrides): save(folder/'provider.json',{'response':evidence|overrides})
    provider()
    (folder/'first').write_text('')
    def probe_state(): return php('state.php',order['order_id'])
    initial=probe_state()
    assert (initial['balance'],initial['debits'],initial['grant_writes'],initial['course_open'])==(800,0,0,False), initial
    servers={}
    try:
        for src in ('return','webhook'):
            n=port()
            p=subprocess.Popen(['php','-S',f'127.0.0.1:{n}','router.php'],env=env|{'TRIAL_RUN_DIR':str(folder)},stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            url=f'http://127.0.0.1:{n}'
            servers[src]=(p,url)
            for _ in range(80):
                try:
                    with request.urlopen(url+'/ready',timeout=.3) as resp:
                        if resp.read()==b'ready': break
                except OSError: time.sleep(.05)
            else: raise RuntimeError('HTTP worker startup failed')
        def notify(src, valid=True):
            url=servers[src][1]
            event={'merchantOrderId':order['reference'],'paymentStatus':'SUCCESS','transactionId':evidence['transactionId']}
            if src=='return':
                q=parse.urlencode(event)
                req=request.Request(url+'/return?'+q+'&signature='+(sign(q.encode()) if valid else '0'*64))
            else:
                body=json.dumps({'data':event},separators=(',',':')).encode()
                req=request.Request(url+'/webhook', data=body, headers={'Content-Type':'application/json','X-Kashier-Signature':sign(body) if valid else '0'*64})
            try:
                with request.urlopen(req,timeout=45) as resp: return json.load(resp)
            except error.HTTPError as e: raise RuntimeError(e.read().decode()) from e
        assert notify('return',False)['outcome']=='invalid_signature'
        provider(paymentStatus='PENDING')
        assert notify('return')['outcome']=='unconfirmed'
        provider(amount='239.00')
        assert notify('webhook')['outcome']=='terms_mismatch'
        assert probe_state()==initial
        provider()
        (folder/'first').write_text(first)
        with ThreadPoolExecutor(2) as pool:
            futures=[pool.submit(notify,s) for s in ('return','webhook')]
            replies=[f.result() for f in futures]
        result={v['source']:v for v in replies}
        second='webhook' if first=='return' else 'return'
        assert result[first]['outcome']=='settled' and result[second]['outcome']=='settled', replies
        assert result[first]['connection']!=result[second]['connection'] and result[second]['wait_ms']>=180, replies
        final=probe_state()
        assert [final[k] for k in ('order_count','debits','invoices','receipts','grant_writes')]==[1]*5,final
        assert final['balance']==200 and final['debit_coins']==600 and final['plan_linked'] and final['funding_orders']==0 and final['course_open'] and float(final['invoice_amount'])==240 and float(final['invoice_base'])==300,final
        (folder/'first').write_text('')
        assert notify('webhook')['outcome']=='settled'
        assert notify('return')['outcome']=='settled'
        assert final==probe_state()
        return {'first':first,'order':order,'concurrent':replies,'before':initial,'after':final,'replay_unchanged':True,'ignored':['unsigned return','provider pending','amount mismatch']}
    finally:
        for p,_ in servers.values():
            p.terminate()
            p.wait(timeout=10)
if __name__=='__main__':
    subprocess.run(['php','prepare.php'],env=env,check=True)

    reports=[scenario(first) for first in ('return','webhook')]
    prices=php('boundaries.php')
    print(json.dumps({'prices':prices,'races':reports},indent=2))

