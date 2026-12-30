"""smoke.py PROCESSWIRE_FOLDER : takes an installed ProcessWire (admin 'boss', password 'Test12345!', served at localhost:8097), installs the module,
opens Setup > Before Launch as a superuser does, puts one mistake of each kind in the site, checks that each is named and that right ones aren't,
mends the site and checks that nothing is left. PHP=path of php (default: php). SHOT=1 keeps pictures."""
import hashlib, http.cookiejar, os, re, shutil, subprocess, sys, tempfile, time, urllib.error, urllib.parse, urllib.request

S = os.path.abspath(sys.argv[1]); HERE = os.path.dirname(os.path.abspath(__file__)); PHP = os.environ.get('PHP', 'php')
B = 'http://localhost:8097'; T = tempfile.mkdtemp(); ERR = T + '/err.txt'
M = S + '/site/modules/ProcessBeforeLaunch'
shutil.rmtree(M, ignore_errors=True); os.makedirs(M); shutil.copy(HERE + '/../ProcessBeforeLaunch.module.php', M)
open(T + '/router.php', 'w').write(
    "<?php $p=urldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)); if($p!=='/' && is_file($_SERVER['DOCUMENT_ROOT'].$p) && !preg_match('/\\.php$/',$p)) return false;"
    "$_GET['it']=$p; $_SERVER['SCRIPT_NAME']='/index.php'; $_SERVER['SCRIPT_FILENAME']=$_SERVER['DOCUMENT_ROOT'].'/index.php'; chdir($_SERVER['DOCUMENT_ROOT']); require 'index.php';")
bad = 0


def php(code):
    """runs code inside ProcessWire"""
    f = T + '/do.php'
    open(f, 'w').write("<?php namespace ProcessWire; include '%s/index.php'; $pages=wire('pages'); $fields=wire('fields'); $templates=wire('templates'); $config=wire('config'); $modules=wire('modules'); $roles=wire('roles'); $users=wire('users'); wire('users')->setCurrentUser(wire('users')->get('boss'));\n%s" % (S, code))
    r = subprocess.run([PHP, f], capture_output=True, text=True, cwd=S)
    if r.returncode or re.search('Fatal|Uncaught', r.stdout + r.stderr): sys.exit('php failed: ' + (r.stdout + r.stderr)[-1500:])
    return r.stdout


def config(old, new):
    p = S + '/site/config.php'; t = open(p).read(); assert old in t, old; os.chmod(p, 0o644); open(p, 'w').write(t.replace(old, new)); time.sleep(2.2)  # opcache of the server


jar = http.cookiejar.CookieJar(); web = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def get(path, **form):
    try: return web.open(urllib.request.Request(B + path, urllib.parse.urlencode(form).encode() if form else None, {'User-Agent': 'smoke'}), timeout=60).read().decode()
    except urllib.error.HTTPError as x:
        if x.code >= 500: print(path, x.code, re.sub(r'\s+', ' ', re.sub('<[^>]+>', ' ', x.read().decode()))[-1500:], open(ERR).read()[-1500:])
        raise


def login():
    h = get('/processwire/'); n, v = re.search(r"name='(TOKEN[^']+)' value='([^']+)'", h).groups()
    h = get('/processwire/', **{n: v, 'login_name': 'boss', 'login_pass': 'Test12345!', 'login_submit': 'Login'})
    if 'login_pass' in h: sys.exit('not signed in')


def read():
    h = get('/processwire/setup/before-launch/')
    if "id='before-launch'" not in h: sys.exit('no list on the page:\n' + re.sub('<[^>]+>', ' ', h)[-1500:])
    rows = [(l, re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', b)).strip()) for l, b in re.findall(r"<tr class='before-launch-(\w+)'>(.*?)</tr>", h, re.S)]
    if os.environ.get('LIST'): [print('   ', *r) for r in rows]
    return rows


def say(ok, *words):
    global bad
    bad += not ok; print('ok  ' if ok else 'FAIL', *words)


def want(rows, level, words, there=True):
    say(any(l == level and words in t for l, t in rows) == there, level, words if there else 'NOT: ' + words)


def state():
    """what stands in the database and the files, without what ProcessWire itself notes at a visit"""
    d = php("$o=''; foreach(wire('database')->query($config->dbType=='sqlite' ? \"select name from sqlite_master where type='table'\" : 'show tables') as $r) { if(preg_match('/^(caches|sessions|session_login_throttle|modules)/',$r[0])) continue; $o.=$r[0].md5(serialize(wire('database')->query(\"select * from `$r[0]`\")->fetchAll(\\PDO::FETCH_NUM))).\"\\n\"; } echo $o;")
    f = {}
    for a, _, n in os.walk(S + '/site'):
        if re.search(r'/assets/(cache|logs|sessions|database)', a): continue
        for x in n: f[a + '/' + x] = hashlib.md5(open(a + '/' + x, 'rb').read()).hexdigest()
    return d, f


def shot():
    from playwright.sync_api import sync_playwright
    with sync_playwright() as p:
        b = p.chromium.launch(); os.makedirs('shots', exist_ok=True)
        for name, w, h in (('list', 1200, 900), ('phone', 390, 844)):
            c = b.new_context(viewport={'width': w, 'height': h}, user_agent='smoke')
            c.add_cookies([{'name': x.name, 'value': x.value, 'domain': 'localhost', 'path': '/'} for x in jar]); t = c.new_page()
            t.goto(B + '/processwire/setup/before-launch/'); t.wait_for_timeout(1500)
            t.screenshot(path=f'shots/{name}.png'); t.screenshot(path=f'shots/{name}-whole.png', full_page=True)
        b.close()


server = subprocess.Popen([PHP, '-d', 'session.save_path=' + T, '-d', 'opcache.enable=0', '-S', 'localhost:8097', '-t', S, T + '/router.php'], stdout=subprocess.DEVNULL, stderr=open(ERR, 'w'))
try:
    print(php("$modules->refresh(); $modules->install('ProcessBeforeLaunch'); echo $config->version, ' ', PHP_VERSION, ' ', $modules->isInstalled('ProcessBeforeLaunch') ? 'installed' : 'NOT INSTALLED';"))
    for _ in range(50):
        try: get('/'); break
        except urllib.error.HTTPError: break
        except OSError: time.sleep(.2)
    login()
    print('--- a site as the installer left it'); rows = read()
    for w in ('/install.php: delete it', '/site/install:', 'Homepage content', 'Debug mode : on', 'Host names : only localhost:8097'): want(rows, 'mend', w)
    for w in ('Mail for errors', 'Address of the admin', 'Superusers without a mail address'): want(rows, 'look', w)
    for w in ('Links to pages', 'Test addresses', 'Filler text', 'Pictures and files'): want(rows, 'fine', w)

    print('--- one mistake of each kind')
    php(r'''
$t=$templates->get('basic-page'); $fg=$t->fieldgroup;
$modules->install('FieldtypeRepeater'); $modules->install('PagePathHistory');
function add($name,$type,$fg,$more=array()){ $f=new Field(); $f->type=wire('modules')->get($type); $f->name=$name; $f->label=ucfirst($name); foreach($more as $k=>$v) $f->set($k,$v); $f->save(); $fg->add($f); $fg->save(); return $f; }
add('body','FieldtypeTextarea',$fg,array('contentType'=>1)); add('notes','FieldtypeTextarea',$fg); add('site','FieldtypeURL',$fg); add('photos','FieldtypeImage',$fg,array('extensions'=>'jpg png','maxFiles'=>0));
$r=add('parts','FieldtypeRepeater',$fg); $rt=(function($r) { return $this->getRepeaterTemplate($r); })->call($r->type, $r); $rt->fieldgroup->add($fields->get('body')); $rt->fieldgroup->save();
$t2=new Template(); $f2=new Fieldgroup(); $f2->name='block'; $f2->add($fields->get('title')); $f2->save(); $t2->name='block'; $t2->fieldgroup=$f2; $t2->save();
$t3=new Template(); $f3=new Fieldgroup(); $f3->name='shop'; $f3->add($fields->get('title')); $f3->save(); $t3->name='shop'; $t3->fieldgroup=$f3; $t3->urlSegments=1; $t3->allowPageNum=1; $t3->save(); copy($config->paths->templates.'basic-page.php',$config->paths->templates.'shop.php');
function page_($title,$more=array(),$template='basic-page',$status=1){ $p=new Page(); $p->template=$template; $p->parent=wire('pages')->get('/'); $p->title=$title; $p->status=$status; $p->save(); foreach($more as $k=>$v) $p->set($k,$v); $p->save(); return $p; }
page_('Winter storage',array(),'basic-page',Page::statusUnpublished); $x=page_('Old boats'); $pages->trash($x); page_('Block one',array(),'block'); page_('Shop',array(),'shop'); page_('Boats'); page_('Rope <b>& "tar"',array(),'basic-page',Page::statusUnpublished); page_('Prices'); $p=page_('Prices two'); $p->title='prices'; $p->save();
$p=page_('Moved'); $p->name='moved-on'; $p->save(); $modules->get('PagePathHistory')->addPathHistory($p,'/moved/'); page_('Tide table',array(),'basic-page',Page::statusHidden);
$p=page_('Our workshop',array('body'=>'<p><a href="/winter-storage/">a</a> <a href="https://harbour.org/gone/">b</a> <a href="/block-one/">c</a> <a href="../old-boats/">d</a> <a href="/boats/red/">e</a> <a href="http://localhost:8000/boats/">f</a>
 <a href="/boats/">fine</a> <a href="/boats">fine</a> <a href="https://www.harbour.org/boats/#top">fine</a> <a href="../boats/?a=1">fine</a> <a href="/shop/red/">fine</a> <a href="/shop/page2/">fine</a> <a href="/moved/">fine</a> <a href="/tide-table/">fine</a>
 <a href="/answers/hello">fine</a> <a href="mailto:a@b.org">fine</a> <a href="#x">fine</a> <a href="https://elsewhere.org/none">fine</a> <a href="/">fine</a> <a href="tel:1">fine</a> <a href="/site/assets/files/none/list.pdf">g</a> <img src="http://pics.org/a.jpg" alt="b"></p>',
 'notes'=>"See [the yard](/yard/) and [the boats](/boats/) and ![x](/site/assets/files/1/no.png)",'site'=>'http://harbour.test/x'));
$im=imagecreatetruecolor(20,20); imagepng($im,$config->paths->cache.'a.png'); copy($config->paths->cache.'a.png',$config->paths->cache.'b.png');
$p->of(false); $p->photos->add($config->paths->cache.'a.png'); $p->photos->add($config->paths->cache.'b.png'); $p->save(); $p->photos->first()->description='A yard'; $p->save('photos'); unlink($p->photos->first()->filename);
$part=$p->parts->getNew(); $part->body='<p>Lorem ipsum dolor <a href="/in-a-repeater/">x</a></p>'; $part->save(); $p->parts->add($part); $p->save();
$roles->get('guest')->of(false); $g=$roles->get('guest'); $g->of(false); $g->addPermission('page-edit'); $g->save();
''')
    config("array('localhost:8097', '127.0.0.1:8097')", "array('harbour.org', 'localhost:8097')")
    open(S + '/site/init.php', 'a').write("\n<?php $wire->addHook('/answers/{name}', function($event) { return 'hello'; });" if '?>' in open(S + '/site/init.php').read() else "\n$wire->addHook('/answers/{name}', function($event) { return 'hello'; });")
    open(S + '/robots.txt', 'w').write('User-agent: *\nDisallow: /\n')
    print('--- does ProcessWire itself see these addresses as we do?')
    stranger = urllib.request.build_opener()
    for path, code in (('/winter-storage/', 404), ('/gone/', 404), ('/block-one/', 404), ('/old-boats/', 404), ('/boats/red/', 404), ('/yard/', 404), ('/boats/', 200), ('/boats', 200), ('/shop/red/', 200), ('/shop/page2/', 200), ('/moved/', 200), ('/tide-table/', 200), ('/answers/hello', 200)):
        try: got = stranger.open(urllib.request.Request(B + path, headers={'User-Agent': 'stranger'})).status
        except urllib.error.HTTPError as x: got = x.code
        say(got == code, path, got)
    before = state(); rows = read(); after = state()
    for w in ('leads to an unpublished page, &quot;Winter storage&quot; (/winter-storage/)', 'a page that is not there (https://harbour.org/gone/)', 'a page without a template file, &quot;Block one&quot;', '(../old-boats/)', '(/boats/red/)', '(/yard/)', '(/in-a-repeater/)',
              'http://localhost:8000/boats/', 'http://harbour.test/x', '/site/assets/files/none/list.pdf', '/site/assets/files/1/no.png', 'Photos: a.png', 'Filler text', 'What a visitor may do : page-edit', 'robots.txt'): want(rows, 'mend', w)
    for w in ('Same title', 'Pictures without a description', 'Photos: 1', 'http://pics.org/a.jpg', 'Unpublished pages'): want(rows, 'look', w)
    want(rows, 'fine', 'Host names : harbour.org')
    want(rows, 'look', 'Rope &lt;b&gt;&amp; &quot;tar&quot;')
    links = ' '.join(t for l, t in rows if t.startswith('Mend Links')); n = links.count('leads to')
    say(n == 7, 'seven wrong links and none of the right ones:', n, '' if n == 7 else '\n     ' + '\n     '.join(links.split('leads to')))
    say(before == after, 'nothing written while reading', [a for a, b in zip(before[0].split('\n'), after[0].split('\n')) if a != b], [k for k in after[1] if before[1].get(k) != after[1][k]])
    if os.environ.get('SHOT'): shot()

    print('--- the same site, mended')
    php(r'''$pages->delete($pages->get('/our-workshop/'),true); $g=$roles->get('guest'); $g->of(false); $g->removePermission('page-edit'); $g->save(); $p=$pages->get('/prices-two/'); $p->of(false); $p->title='Prices two'; $p->save(); foreach($pages->find('status>='.Page::statusUnpublished.', include=unpublished, has_parent!=2') as $p) $pages->delete($p,true);
$u=$users->get('boss'); $u->of(false); $u->email='boss@harbour.org'; $u->save();''')
    config('$config->debug = true;', '$config->debug = false; $config->adminEmail = "boss@harbour.org";')
    open(S + '/robots.txt', 'w').write('User-agent: BadBot\nDisallow: /\n\nUser-agent: *\nDisallow: /private\n'); os.remove(S + '/install.php'); shutil.rmtree(S + '/site/install')
    for f, w in (('home.php', 'Homepage content'), ('_main.php', 'Default content')):
        p = S + '/site/templates/' + f; t = open(p).read(); open(p, 'w').write(t.replace(w, 'We mend boats'))
    rows = read(); left = [t for l, t in rows if l == 'mend']; say(not left, 'nothing to mend', left)

    try: out = urllib.request.build_opener().open(urllib.request.Request(B + '/processwire/setup/before-launch/', headers={'User-Agent': 'stranger'})).read().decode()
    except urllib.error.HTTPError as x: out = x.read().decode()
    say("id='before-launch'" not in out, 'a stranger sees nothing of it')
    logs = ''.join(open(f).read() for f in [ERR] + [S + '/site/assets/logs/' + x for x in os.listdir(S + '/site/assets/logs')])
    e = [l for l in logs.split('\n') if 'BeforeLaunch' in l and re.search('Fatal|Warning|Deprecated|Notice|Error', l)]; say(not e, 'no PHP warnings of ours', e[:4])
    php("$modules->uninstall('ProcessBeforeLaunch');"); say('gone' in php("echo $pages->get('name=before-launch, include=all')->id ? 'still there' : 'gone';"), 'uninstalled, its page is gone')
finally:
    server.kill()
print('all right' if not bad else f'{bad} wrong'); sys.exit(bool(bad))
