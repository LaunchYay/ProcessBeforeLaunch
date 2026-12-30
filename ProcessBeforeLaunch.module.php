<?php namespace ProcessWire;

/**
 * Before Launch
 *
 * Reads pages and settings and names what visitors would trip over, before they do.
 * It changes nothing and asks nothing of any other server.
 *
 * https://github.com/LaunchYay/ProcessBeforeLaunch
 * MIT license
 *
 */

class ProcessBeforeLaunch extends Process {

	const MEND = 'mend';
	const LOOK = 'look';
	const FINE = 'fine';

	/** How many places are named under one finding */
	const SHOWN = 10;

	/** How many pages are read */
	const MOST = 5000;

	/** @var array findings, each with level, check, found and where */
	protected $found = array();

	/** @var array places per kind of finding in pages */
	protected $places = array();

	/** @var array names of this site, in lowercase and without a port */
	protected $own = array();

	/** @var Page the page that a visitor or an editor knows, while its fields are read */
	protected $page;

	public static function getModuleInfo() {
		return array(
			'title' => 'Before Launch',
			'summary' => 'Reads your pages and settings and names what visitors would trip over: links to unpublished or missing pages, lost files, test addresses, filler text, debug mode, leftovers of the installer. Changes nothing.',
			'version' => '1.0.0',
			'author' => 'LaunchYay',
			'href' => 'https://github.com/LaunchYay/ProcessBeforeLaunch',
			'icon' => 'check-square-o',
			'requires' => array('ProcessWire>=3.0.200', 'PHP>=7.4'),
			'permission' => 'before-launch',
			'permissions' => array('before-launch' => 'See what is left to do before the launch'),
			'page' => array('name' => 'before-launch', 'parent' => 'setup', 'title' => 'Before Launch'),
		);
	}

	/**
	 * The page Setup > Before Launch
	 *
	 */
	public function ___execute() {
		$sanitizer = $this->wire()->sanitizer;
		$found = $this->look();
		$count = array(self::MEND => 0, self::LOOK => 0, self::FINE => 0);
		foreach($found as $one) $count[$one['level']]++;
		$label = array(
			self::MEND => array('uk-label uk-label-danger', $this->_('Mend')),
			self::LOOK => array('uk-label uk-label-warning', $this->_('Look')),
			self::FINE => array('uk-label uk-label-success', $this->_('Fine')),
		);

		$out = "<p id='before-launch-count'><strong>" .
			($count[self::MEND] ? sprintf($this->_n('%d thing to mend', '%d things to mend', $count[self::MEND]), $count[self::MEND]) : $this->_('Nothing to mend')) . '</strong>, ' .
			sprintf($this->_('%1$d to look at yourself, %2$d fine.'), $count[self::LOOK], $count[self::FINE]) . '</p>';
		$out .= "<table id='before-launch' class='uk-table uk-table-divider uk-table-justify uk-table-small'><tbody>";
		foreach($found as $one) {
			list($class, $word) = $label[$one['level']];
			$out .= "<tr class='before-launch-$one[level]'><td class='uk-table-shrink'><span class='$class'>$word</span></td>" .
				"<td style='overflow-wrap:anywhere'><strong>" . $sanitizer->entities1($one['check']) . '</strong>: ' . $sanitizer->entities1($one['found']);
			if($one['where']) {
				$out .= "<ul class='uk-margin-remove-bottom uk-margin-small-top'>";
				foreach(array_slice($one['where'], 0, self::SHOWN) as $place) {
					$title = $sanitizer->entities1($place['title']); // translations come encoded already
					$out .= '<li>' . ($place['url'] ? "<a href='" . $sanitizer->entities($place['url']) . "'>$title</a>" : $title) .
						($place['note'] === '' ? '' : ' ' . $sanitizer->entities1($place['note'])) . '</li>';
				}
				$more = count($one['where']) - self::SHOWN;
				if($more > 0) $out .= '<li>' . sprintf($this->_('and %d more'), $more) . '</li>';
				$out .= '</ul>';
			}
			$out .= '</td></tr>';
		}
		return $out . "</tbody></table><p class='detail'>" .
			$this->_('It read what is published on this site and changed nothing. Links to other sites, the code of your templates, and Table and Combo fields are not looked at.') . '</p>';
	}

	/**
	 * All findings: what to mend first, then what to look at, then what is fine
	 *
	 * @return array of arrays with level (mend, look or fine), check, found and where (title, url, note)
	 *
	 */
	public function look() {
		$this->found = $this->places = $this->own = array();
		$config = $this->wire()->config;
		foreach(array_merge((array) $config->httpHosts, array((string) $config->httpHost)) as $host) {
			$host = strtolower(preg_replace('/:\d+$/', '', trim((string) $host)));
			if($host !== '') $this->own[$host] = $host;
		}
		$this->installer();
		$this->pages();
		$this->settings();
		$this->people();
		$this->log();
		$sorted = array();
		foreach(array(self::MEND, self::LOOK, self::FINE) as $level) {
			foreach($this->found as $one) if($one['level'] === $level) $sorted[] = $one;
		}
		return $sorted;
	}

	/*** WHAT THE INSTALLER LEFT *********************************************************************/

	protected function installer() {
		$config = $this->wire()->config;
		$where = array();
		foreach(array('install.php', 'install-config.php', 'site/install') as $file) {
			if(file_exists($config->paths->root . $file)) $where[] = $this->thing("/$file:", $this->_('delete it, only the installer needs it'));
		}
		// The words that stand in the site profile "blank"
		foreach(array('home.php' => 'Homepage content', '_main.php' => 'Default content') as $file => $words) {
			$file = $config->paths->templates . $file;
			if(!is_file($file) || !preg_match('/>\s*' . $words . '\s*</', (string) file_get_contents($file))) continue;
			if($words === 'Default content' && $config->appendTemplateFile !== '_main.php') continue;
			$where[] = $this->thing('/site/templates/' . basename($file), sprintf($this->_('still says "%s"'), $words));
		}
		$this->say($where ? self::MEND : self::FINE, $this->_('Left by the installer'), $where ? $this->_('not needed any more') : $this->_('nothing'), $where);
	}

	/*** PAGES ***************************************************************************************/

	protected function pages() {
		$pages = $this->wire()->pages;
		$config = $this->wire()->config;
		$titles = array();
		$n = 0;
		$skip = "has_parent!=$config->adminRootPageID, id!=$config->adminRootPageID|$config->trashPageID, template!=admin";
		foreach($pages->findMany("include=hidden, $skip, sort=id, limit=" . self::MOST) as $page) {
			$n++;
			$this->page = $page;
			$opens = $page->template->filenameExists() && $page->hasAccessRole('guest');
			if($opens && $page->id != $config->http404PageID) {
				$title = trim(html_entity_decode((string) $page->getUnformatted('title'), ENT_QUOTES, 'UTF-8'));
				if($title === '' && $page->template->fieldgroup->hasField('title')) {
					$this->place('untitled');
				} else if($title !== '') {
					$titles[mb_strtolower($title)][] = $this->thing($title, $page->path, $page->editUrl());
				}
			}
			$this->fields($page);
		}
		foreach($titles as $same) {
			if(count($same) > 1) foreach($same as $one) $this->places['same'][] = $one;
		}
		foreach($pages->findMany("include=unpublished, status>=" . Page::statusUnpublished . ", $skip, sort=-modified, limit=100") as $page) {
			$this->page = $page;
			$this->place('unpublished', $page->path);
		}

		$redirects = $this->wire()->modules->isInstalled('ProcessRedirects') || $this->wire()->modules->isInstalled('ProcessJumplinks');
		$kinds = array(
			'links' => array(
				$redirects ? self::LOOK : self::MEND,
				$this->_('Links to pages'),
				$redirects ? $this->_('lead to a 404, unless one of your redirects catches them') : $this->_('lead where a visitor gets a 404'),
				$this->_('none that breaks')
			),
			'files' => array(self::MEND, $this->_('Pictures and files'), $this->_('are used and are not there'), $this->_('all there')),
			'test' => array(self::MEND, $this->_('Test addresses'), $this->_('stand in your pages, and work on your own computer only'), $this->_('none')),
			'filler' => array(self::MEND, $this->_('Filler text'), $this->_('is still there'), $this->_('none')),
			'untitled' => array(self::MEND, $this->_('Pages without a title'), $this->_('can be opened by anybody'), $this->_('none')),
			'plain' => array(self::LOOK, $this->_('Without https'), $this->_('pictures or files that a browser may block on a safe page'), ''),
			'same' => array(self::LOOK, $this->_('Same title'), $this->_('so nobody can tell these apart in search results'), ''),
			'alt' => array(self::LOOK, $this->_('Pictures without a description'), $this->_('right for decoration, wrong for a picture that says something'), ''),
			'unpublished' => array(self::LOOK, $this->_('Unpublished pages'), $this->_('is one of these meant to be there on the day?'), ''),
		);
		foreach($kinds as $kind => $k) {
			if(!empty($this->places[$kind])) {
				$this->say($k[0], $k[1], $k[2], $this->places[$kind]);
			} else if($k[3] !== '') {
				$this->say(self::FINE, $k[1], $k[3]);
			}
		}
		if($n >= self::MOST) $this->say(self::LOOK, $this->_('Pages read'), sprintf($this->_('only the first %d, so the rest of this site is not judged'), $n));
	}

	/**
	 * Read the fields of a page, and those of the repeaters in it
	 *
	 */
	protected function fields(Page $page, $deep = 0) {
		$of = $page->of();
		if($of) $page->of(false);
		foreach($page->template->fieldgroup as $field) {
			$field = $page->template->fieldgroup->getFieldContext($field);
			$type = $field->type;
			if(!$type) continue;
			if($type instanceof FieldtypeRepeater) {
				$value = $page->getUnformatted($field->name);
				$items = $value instanceof Page ? array($value) : $value;
				if($deep < 5 && (is_array($items) || $items instanceof PageArray)) {
					foreach($items as $item) {
						if($item->id && !$item->isUnpublished() && !$item->isHidden()) $this->fields($item, $deep + 1);
					}
				}
			} else if($type instanceof FieldtypeFile) {
				$files = $page->getUnformatted($field->name);
				if(!$files instanceof Pagefiles) continue;
				$bare = 0;
				foreach($files as $file) {
					if(!is_file($file->filename)) $this->place('files', $field->getLabel() . ': ' . $file->basename);
					if($type instanceof FieldtypeImage && $field->get('descriptionRows') !== 0 && trim((string) $file->description) === '') $bare++;
				}
				if($bare) $this->place('alt', $field->getLabel() . ': ' . $bare);
			} else if($type instanceof FieldtypeText) { // Textarea, URL, email and the ones for more languages build on it
				$rich = $type instanceof FieldtypeTextarea && (int) $field->get('contentType') > 0;
				foreach($this->values($page->getUnformatted($field->name)) as $text) {
					if($type instanceof FieldtypeURL) {
						$this->address($text, $page, false);
					} else {
						$this->text($text, $page, $rich);
					}
				}
			}
		}
		if($of) $page->of(true);
	}

	/**
	 * The text of a value, once for each language that has its own
	 *
	 */
	protected function values($value) {
		$all = array();
		$languages = $this->wire()->languages;
		if($languages && is_object($value) && method_exists($value, 'getLanguageValue')) {
			foreach($languages as $language) $all[] = trim((string) $value->getLanguageValue($language->id));
		} else {
			$all[] = trim((string) $value);
		}
		return array_filter(array_unique($all), 'strlen');
	}

	protected function text($text, Page $page, $rich) {
		if(preg_match('/\b(lorem ipsum|dolor sit amet)\b/i', strip_tags($text))) $this->place('filler');
		$seen = array();
		if($rich || strpos($text, '</') !== false) {
			$old = libxml_use_internal_errors(true);
			$doc = new \DOMDocument();
			$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $text . '</div>', LIBXML_NONET);
			libxml_clear_errors();
			libxml_use_internal_errors($old);
			foreach(array('a' => 'href', 'img' => 'src', 'source' => 'src', 'video' => 'src', 'audio' => 'src', 'iframe' => 'src') as $tag => $attribute) {
				foreach($doc->getElementsByTagName($tag) as $node) {
					/** @var \DOMElement $node */
					$seen[trim($node->getAttribute($attribute))] = $tag !== 'a';
				}
			}
		}
		if(!$rich && preg_match_all('/(!?)\[[^\]\n]*\]\(\s*<?([^\s)>]+)/', $text, $m)) { // Markdown
			foreach($m[2] as $i => $address) $seen[$address] = $m[1][$i] === '!';
		}
		foreach($seen as $address => $loads) $this->address((string) $address, $page, $loads);
	}

	/**
	 * One address that stands in a page: is it ours, and does it lead anywhere?
	 *
	 */
	protected function address($address, Page $page, $loads) {
		$config = $this->wire()->config;
		if($address === '' || $address[0] === '#' || preg_match('#^(?!https?:)[a-z][a-z0-9+.-]*:#i', $address)) return;
		if(preg_match('#^(https?:)?//#i', $address)) {
			$full = strpos($address, '//') === 0 ? "http:$address" : $address;
			$host = strtolower((string) parse_url($full, PHP_URL_HOST));
			if($this->isTestHost($host)) {
				$this->place('test', $address);
				return;
			}
			if(!$this->isOwn($host)) {
				if($loads && stripos($address, 'http://') === 0) $this->place('plain', $address);
				return;
			}
			$path = (string) parse_url($full, PHP_URL_PATH);
		} else {
			$path = preg_replace('/[?#].*$/', '', $address);
			if($path === '') return;
			if($path[0] !== '/') $path = preg_replace('#[^/]*$#', '', $this->page->url()) . $path;
		}
		$path = $this->tidy(rawurldecode($path));
		$root = $config->urls->root;
		if(strpos("$path/", $root) !== 0) return; // above this site on the same server
		$rest = (string) substr($path, strlen($root));
		if($rest === '' || file_exists($config->paths->root . $rest)) return;
		if(preg_match('#^(site|wire)/#', $rest)) {
			$this->place('files', $address);
			return;
		}
		$wrong = $this->wrongWith("/$rest");
		if($wrong) $this->place('links', sprintf($this->_('leads to %1$s (%2$s)'), $wrong, $address));
	}

	/**
	 * What is wrong with this path, by ProcessWire's own rules. Blank: fine, or not ours to judge.
	 *
	 */
	protected function wrongWith($path) {
		$pages = $this->wire()->pages;
		$hooks = $this->wire('hooks');
		$path = $this->wire()->sanitizer->pagePathNameUTF8($path);
		if($hooks && $hooks->hasPathHooks($path)) return ''; // a hook may answer there
		$result = $pages->pathFinder()->get($path, array('verbose' => false));
		$id = (int) $result['page']['id'];
		if($result['response'] >= 400 || !$id) {
			$page = $pages->getByPath($path, array('allowUnpublished' => true, 'allowUrlSegments' => false));
			if(!$page->id && $this->wire()->modules->isInstalled('PagePathHistory')) { // the path finder of older versions doesn't ask it
				$page = $this->wire()->modules->get('PagePathHistory')->getPage($path);
			}
			if(!$page->id) return $this->_('a page that is not there');
			$id = $page->id;
		}
		$page = $pages->getOneById($id);
		if($page->isTrash()) return $this->_('a page in the trash');
		if($page->isUnpublished()) return sprintf($this->_('an unpublished page, "%s"'), $page->getUnformatted('title'));
		if(!$page->template->filenameExists()) return sprintf($this->_('a page without a template file, "%s"'), $page->getUnformatted('title'));
		return '';
	}

	/*** SETTINGS ************************************************************************************/

	protected function settings() {
		$config = $this->wire()->config;
		$file = array($this->thing('/site/config.php'));

		if($config->debug) {
			$this->say(self::MEND, $this->_('Debug mode'), $this->_('on, so an error shows visitors your code'), $file);
		} else {
			$this->say(self::FINE, $this->_('Debug mode'), $this->_('off'));
		}
		if($config->advanced) $this->say(self::MEND, $this->_('Advanced mode'), $this->_('on, and meant for people who develop ProcessWire itself'), $file);

		$hosts = array();
		foreach((array) $config->httpHosts as $host) if(trim((string) $host) !== '') $hosts[] = trim((string) $host);
		$real = array();
		foreach($hosts as $host) if(!$this->isTestHost(strtolower(preg_replace('/:\d+$/', '', $host)))) $real[] = $host;
		$check = $this->_('Host names');
		if(!$hosts) {
			$this->say(self::LOOK, $check, $this->_('none in $config->httpHosts, so ProcessWire takes the name that a visitor sends'), $file);
		} else if(!$real) {
			$this->say(self::MEND, $check, sprintf($this->_('only %s in $config->httpHosts, so full addresses of pages lead visitors there'), implode(', ', $hosts)), $file);
		} else {
			$this->say(self::FINE, $check, implode(', ', $real));
		}
		if(!$config->https && !$this->isTestHost(strtolower(preg_replace('/:\d+$/', '', (string) $config->httpHost)))) {
			$this->say(self::MEND, 'https', $this->_('you read this page without it, so passwords travel in the open'), array($this->thing('/.htaccess')));
		}
		if(!$config->adminEmail) {
			$this->say(self::LOOK, $this->_('Mail for errors'), $this->_('no $config->adminEmail, so nobody hears of a fatal error'), $file);
		} else if($this->isTestHost(strtolower(substr((string) strrchr($config->adminEmail, '@'), 1)))) {
			$this->say(self::MEND, $this->_('Mail for errors'), sprintf($this->_('goes to %s'), $config->adminEmail), $file);
		}

		$robots = $config->paths->root . 'robots.txt';
		if(is_file($robots) && preg_match('/^\s*user-agent:\s*\*\s*(?:#.*)?$(?:\R(?!\s*user-agent:).*)*?\R\s*disallow:\s*\/\s*(?:#.*)?$/im', (string) file_get_contents($robots))) {
			$this->say(self::MEND, 'robots.txt', $this->_('tells every search engine to stay away'), array($this->thing('/robots.txt')));
		}
		$admin = $this->wire()->pages->get($config->adminRootPageID);
		if($admin->name === 'processwire') {
			$this->say(self::LOOK, $this->_('Address of the admin'), $this->_('/processwire/, the first one that anybody tries'), array($this->thing($this->_('Rename it'), '', $config->urls->admin . "page/edit/?id=$admin->id#ProcessPageEditSettings")));
		}
	}

	/*** PEOPLE **************************************************************************************/

	protected function people() {
		$config = $this->wire()->config;
		$guest = $this->wire()->roles->getGuestRole();
		$may = array();
		foreach($guest->permissions as $permission) {
			if(preg_match('/^(page-(?!view$)|user-admin|profile-edit|logs-)/', $permission->name)) $may[] = $permission->name;
		}
		if($may) {
			$this->say(self::MEND, $this->_('What a visitor may do'), implode(', ', $may), array($this->thing($this->_('Role guest'), '', $config->urls->admin . "access/roles/edit/?id=$guest->id")));
		}
		$where = array();
		foreach($this->wire()->users->find("roles=superuser, sort=name") as $user) {
			if(!$user->isUnpublished() && trim((string) $user->email) === '') $where[] = $this->thing($user->name, '', $user->editUrl());
		}
		if($where) $this->say(self::LOOK, $this->_('Superusers without a mail address'), $this->_('can not get a new password by mail'), $where);
	}

	protected function log() {
		$log = $this->wire()->log;
		$check = $this->_('Errors of the last 7 days');
		$where = array();
		foreach(array('errors', 'exceptions') as $name) {
			if(!is_file($log->getFilename($name))) continue;
			$n = count($log->getEntries($name, array('dateFrom' => time() - 7 * 86400, 'limit' => 100)));
			if($n) $where[] = $this->thing($name, $n > 99 ? $this->_('100 or more') : (string) $n, $this->wire()->config->urls->admin . "setup/logs/view/$name/");
		}
		if($where) {
			$this->say(self::LOOK, $check, $this->_('read them once, a visitor may meet the same'), $where);
		} else {
			$this->say(self::FINE, $check, $this->_('none'));
		}
	}

	/*** HELPERS *************************************************************************************/

	protected function say($level, $check, $found, array $where = array()) {
		$this->found[] = array('level' => $level, 'check' => $check, 'found' => $found, 'where' => $where);
	}

	protected function thing($title, $note = '', $url = '') {
		return array('title' => (string) $title, 'note' => (string) $note, 'url' => (string) $url);
	}

	/**
	 * Name the page that is being read under this kind of finding
	 *
	 */
	protected function place($kind, $note = '') {
		$title = html_entity_decode((string) $this->page->getUnformatted('title'), ENT_QUOTES, 'UTF-8');
		$one = $this->thing($title === '' ? $this->page->path : $title, $note, $this->page->editUrl());
		if(empty($this->places[$kind]) || !in_array($one, $this->places[$kind], true)) $this->places[$kind][] = $one;
	}

	protected function isOwn($host) {
		$bare = preg_replace('/^www\./', '', $host);
		return isset($this->own[$host]) || isset($this->own[$bare]) || isset($this->own["www.$bare"]);
	}

	protected function isTestHost($host) {
		return (bool) preg_match('/^(localhost|127\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|10\.\d+\.\d+\.\d+|staging[.-].+\..+|.+\.(local|test|localhost|invalid|example)|example\.(com|org|net))$/i', $host);
	}

	/**
	 * Resolve . and .. in a path
	 *
	 */
	protected function tidy($path) {
		$out = array();
		foreach(explode('/', $path) as $part) {
			if($part === '..') {
				if(count($out) > 1) array_pop($out);
			} else if($part !== '.') {
				$out[] = $part;
			}
		}
		return implode('/', $out);
	}
}
