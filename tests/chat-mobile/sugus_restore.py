import sys, time, posixpath
sys.path.insert(0, r'D:/ever/douyin/douyin/tests/chat-mobile')
import paramiko

KEY = 'C:/Users/a1033/.ssh/douyin_ops'
JUMP = ('172.81.99.11', 22)
TARGET = ('172.81.98.55', 22)
SITE = '/www/wwwroot/douyin/ai-girl-malaysia.com'
FILES = [
    (r'D:/ever/douyin/douyin/client_overrides/image-sugus/Image.html', SITE + '/Image.html'),
    (r'D:/ever/douyin/douyin/client_overrides/image-sugus/js/customVideo.js', SITE + '/js/customVideo.js'),
]

def conn():
    for _ in range(5):
        try:
            j = paramiko.SSHClient(); j.set_missing_host_key_policy(paramiko.AutoAddPolicy())
            j.connect(JUMP[0], port=JUMP[1], username='root', key_filename=KEY, timeout=50, banner_timeout=50)
            tr = j.get_transport()
            ch = tr.open_channel('direct-tcpip', TARGET, ('127.0.0.1', 0))
            c = paramiko.SSHClient(); c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
            c.connect(TARGET[0], port=TARGET[1], username='root', key_filename=KEY, sock=ch, timeout=50, banner_timeout=50)
            return j, c
        except Exception as ex:
            print('retry', type(ex).__name__); time.sleep(4)
    raise SystemExit('jump fail')

j, c = conn()
i, o, e = c.exec_command(f"ls -l {SITE}/Image.html | awk '{{print $5}}'; md5sum {SITE}/Image.html | cut -c1-32", timeout=60)
print('before:', o.read().decode().strip())

sftp = c.open_sftp()
for lp, rp in FILES:
    sftp.put(lp, rp)
    print('put', posixpath.basename(rp))
sftp.close()

i, o, e = c.exec_command(f"ls -l {SITE}/Image.html {SITE}/js/customVideo.js | awk '{{print $5, $9}}'; md5sum {SITE}/Image.html {SITE}/js/customVideo.js | cut -c1-32", timeout=60)
print('after:', o.read().decode().strip())
c.close(); j.close()
