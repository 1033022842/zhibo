import sys, os, hashlib, time, posixpath
sys.path.insert(0, r'D:/ever/douyin/douyin/tests/chat-mobile')
import paramiko

KEY = 'C:/Users/a1033/.ssh/douyin_ops'
HOST, PORT = '111.90.150.230', 20203
SITE = '/www/wwwroot/douyin/ai-girl-malaysia.com'
LOCAL = r'D:/ever/douyin/douyin/ai-girl-malaysia.com'
EXCLUDE = {'face_swap.js'}

def connect():
    for _ in range(6):
        try:
            c = paramiko.SSHClient(); c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
            c.connect(HOST, port=PORT, username='root', key_filename=KEY, timeout=50, banner_timeout=50)
            return c
        except Exception:
            time.sleep(4)
    raise SystemExit('ssh fail')

cli = connect()
def run(cmd, t=180):
    i, o, e = cli.exec_command(cmd, timeout=t)
    return o.read().decode('utf-8', 'replace') + e.read().decode('utf-8', 'replace')

# 本地 js 清单
local = {}
for name in sorted(os.listdir(os.path.join(LOCAL, 'js'))):
    if not name.endswith('.js') or name in EXCLUDE:
        continue
    p = os.path.join(LOCAL, 'js', name)
    h = hashlib.md5(open(p, 'rb').read()).hexdigest()
    local['js/' + name] = (p, h, os.path.getsize(p))

# 远端 md5
files = ' '.join(f'{SITE}/{k}' for k in local)
out = run(f"md5sum {files} 2>/dev/null")
remote = {}
for line in out.splitlines():
    parts = line.split()
    if len(parts) == 2 and parts[1].startswith(SITE):
        remote[parts[1][len(SITE)+1:]] = parts[0]

diff = [(k, v) for k, v in local.items() if remote.get(k) != v[1]]
print('local js:', len(local), '| remote found:', len(remote), '| diff:', len(diff))
for k, v in diff:
    print('  DIFF', k, v[2], 'remote' if k in remote else 'missing')

sftp = cli.open_sftp()
ok = 0
for k, (p, h, sz) in diff:
    rp = posixpath.join(SITE, k)
    try:
        sftp.put(p, rp); ok += 1
    except Exception as ex:
        print('  PUT FAIL', k, ex)
sftp.close()
print('uploaded:', ok)
print(run(f"ls -l {SITE}/js/shorts.js | awk '{{print $5}}'; grep -c 'Candy' {SITE}/js/shorts.js"))
cli.close()
