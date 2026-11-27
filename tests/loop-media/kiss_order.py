import sys, paramiko, io
sys.path.insert(0, 'douyin/tests/chat-mobile')
PW = 'IeZygHMnp7pAgD9gIE4fjxEc'
c = paramiko.SSHClient()
c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
c.connect('111.90.150.230', port=20203, username='root',
          key_filename='C:/Users/a1033/.ssh/douyin_ops', timeout=40, banner_timeout=40)

def sql(q, db='live_platform'):
    cmd = "mysql -h127.0.0.1 -u%s -p%s %s -N -B -e \"%s\" 2>/dev/null" % ('live_platform', PW, db, q.replace('"', '\\"'))
    i, o, e = c.exec_command(cmd, timeout=60)
    return o.read().decode('utf-8', 'replace')

print('--- tables')
print(sql("show tables like '%order%'"))
print(sql("show tables like '%recharge%'"))
print(sql("show tables like '%wallet%'"))
print(sql("show tables like '%balance%'"))
print('--- recent orders 1150')
print(sql("select id,user_id,amount,tokens,status,created_at from lp_recharge_order where tokens=1150 order by id desc limit 5"))
c.close()
