"""Static checks, not a substitute for php -l or MySQL integration tests."""
import json,re,sys,zipfile,hashlib,subprocess
from pathlib import Path
root=Path(__file__).resolve().parents[2]
web=root/'web'
def ok(cond,label):
    if not cond: raise AssertionError(label)
    print('PASS',label)
for f in ('wizwiz.sh','update.sh','web/install-web.sh'):
    subprocess.run(['bash','-n',str(root/f)],check=True)
ok(True,'Bash syntax (3 scripts)')
for f in ('sw.js','assets/app.js'):
    subprocess.run(['node','--check',str(web/'public'/f)],check=True)
ok(True,'JavaScript syntax (2 scripts)')
m=json.loads((web/'public/manifest.webmanifest').read_text())
ok(m['scope']=='/' and m['display']=='standalone' and m['lang']=='fa','manifest scope and install display')
for icon in m['icons']:
    p=web/'public'/icon['src'].lstrip('/')
    data=p.read_bytes()
    size=tuple(int(x) for x in icon['sizes'].split('x'))
    ok(data[:8]==b'\x89PNG\r\n\x1a\n' and tuple(int.from_bytes(data[i:i+4],'big') for i in [16,20])==size,'manifest icon '+icon['sizes'])
sw=(web/'public/sw.js').read_text()
files=re.search(r'const ASSETS=\[(.*?)\]',sw).group(1)
assets=re.findall(r"'([^']+)'",files)
ok(all((web/'public'/x.lstrip('/')).is_file() for x in assets),'PWA cache allowlist files exist')
ok(all(x.startswith('/assets/') or x in ['/offline.html','/manifest.webmanifest'] for x in assets),'PWA cache limited to static assets')
ok("r.method!=='GET'" in sw and "r.mode==='navigate'" in sw and 'caches.match(r)' in sw,'network-only navigation and POST bypass')
index=(web/'public/index.php').read_text()
ok('hash_equals($_SESSION' in index and 'session_regenerate_id(true)' in index and "'httponly'=>true" in index and "'secure'=>true" in index,'CSRF and session protections present')
ok("WHERE o.userid=?" in index and "WHERE user_id=?" in index,'customer-scoped account queries')
ok('kzmPaymentClaim' not in index and 'UPDATE users SET wallet' not in index and 'INSERT INTO pays' not in index,'web does not mutate payment, wallet or subscription')
bot=(root/'bot.php').read_text()
ok(bot.index('mwBotLoginDispatch();')>bot.index("if($userInfo['phone'] == null"),'login hook follows existing phone gate')
ok(not (root/'baseInfo.php').exists(),'no deployed bot credentials in repository')
checkout=(web/'checkout.php').read_text()
session=(web/'session.php').read_text()
schema=(web/'schema.sql').read_text()
ok("MW_SESSION_TTL=90*86400" in session and "hash('sha256',$token)" in session and "httponly'=>true" in session,'persistent session hashed token and expiry')
ok('function mwRememberUser' in session and 'getChatMember' not in session,'restore session without Telegram API')
ok('mwRememberUser()' in index and 'handoff(' not in index,'no customer Telegram handoff after initial login')
ok('MIDGARD_WEB_CORE' in bot and "if (defined('MIDGARD_WEB_CORE')) return;" in bot,'shared core stops before webhook dispatch')
ok('mwValidateClaim($p,$method)' in bot and 'quote_sig' in checkout,'shared claim validates web quote')
ok("web_card_issued']!==0" in checkout and "FOR UPDATE" in checkout,'card issuance prevents wallet re-payment')
ok("kzmReceiptSend($hash,new CURLFile" in checkout and 'receipt_sha' in schema and 'UNIQUE' in schema,'receipt upload uses shared receipt delivery and digest uniqueness')
ok('is_uploaded_file' in checkout and 'getimagesize' in checkout and '5*1024*1024' in checkout,'upload checks present')
ok("NOT REGEXP '^mw[a-f0-9]{24}$'" in bot and "NOT REGEXP '^mw[a-f0-9]{24}$'" in (root/'settings/rewardReport.php').read_text(),'ordinary bot cleanup and auto-approval skip web invoices')
for fn in ['Buy','Renew','Volume','Day']:
    ok("function kzmApprove"+fn+"($match,$method='card')" in bot,'shared settlement with legacy card default: '+fn)
ok("$fn([1=>$hash],'wallet')" in checkout and 'UPDATE users SET wallet' not in checkout,'web calls shared wallet settlement, no parallel debit')
ok('kzmAsAcquire' in checkout and 'kzmAsIdentity' in checkout,'auto service uses shared lock and identity')
ok('kzmRCoupon(' in index and 'kzmRPrice(' in checkout,'reuse coupon/club price')
if len(sys.argv)>1:
    with zipfile.ZipFile(sys.argv[1]) as z:
        prefix='kzmbot-main/'
        changed=[]
        for n in z.namelist():
            if n.endswith('/'):continue
            local=root/n.removeprefix(prefix)
            if not local.exists() or hashlib.sha256(local.read_bytes()).digest()!=hashlib.sha256(z.read(n)).digest():changed.append(n.removeprefix(prefix))
        ok(set(changed)=={'bot.php','config.php','settings/rewardReport.php','wizwiz.sh','update.sh'},'changed original source files: '+', '.join(changed))
if len(sys.argv)>2:
    dump=Path(sys.argv[2]).read_text()
    schema={k:set(re.findall(r'^\s*`([^`]+)`\s+',v,re.M)) for k,v in re.findall(r'CREATE TABLE `([^`]+)` \((.*?)\n\) ENGINE=',dump,re.S)}
    requirements={
      'users':'userid name wallet phone step is_agent',
      'orders_list':'id userid remark server_id fileid expire_date status uuid amount agent_bought',
      'pays':'user_id type price state request_date id hash_id description plan_id volume day kzm_reward_gross agent_bought',
      'server_plans':'id catid server_id title days volume price active inbound_id protocol custom_sni',
      'server_categories':'id title parent',
      'server_info':'id title active state ucount',
      'server_config':'id type',
      'kzm_auto_service':'order_id enabled',
      'kzm_digital_plans':'id category title usd_cents active revision', 'increase_plan':'id volume price', 'increase_day':'id volume price', 'kzm_referral_rewards':'inviter_id reward_amount credited_at'
    }
    for table,cols in requirements.items():ok(set(cols.split())<=schema.get(table,set()),'uploaded schema compatibility: '+table)
    print('SCHEMA table count:',len(schema),'(data rows not exported)')
print('PHP syntax and MySQL integration: run separately on PHP/MySQL test host.')
