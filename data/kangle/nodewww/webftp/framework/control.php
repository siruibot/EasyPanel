<?php
class Control
{
	static public $__instance;
	/* $__out / $_tpl 由构造函数以 `$this->` 形式赋值，声明为 static 会在 PHP 8.2+
	 * 触发「Accessing static property as non static」通知，并额外创建动态属性
	 * （PHP 8.2 弃用）。它们本就是每个控制器实例各自的引用，改为实例属性。 */
	public $__out;
	public $_tpl;

	/**
	 * 控制器构造函数
	 *
	 * 当子类实现自己的控制器构造函数时，必须在构造函数体内第一行调用： parent::__construct();
	 */
	public function __construct()
	{
		global $__core_env;
		// 流水号仅用于页面/操作标识，不承担安全语义；使用 CSPRNG 避免可预测性。
		$rand = function_exists('random_int') ? random_int(1000, 9999) : rand(1000, 9999);
		$__core_env['__LIUSHUIHAO__'] = time() . $rand;
		$this->__out = &$__core_env['out'];
		$this->_tpl = tpl::singleton();

		// CSRF 中央守卫（AD-2 / D1）。
		// 为什么挂在这里：dispatch 里 `$inst = new $class();` 是无条件执行的，
		// 且全部 32 个自定义构造函数的控制器都调用了 parent::__construct()（已核实）。
		// 因此这一处挂载即可覆盖所有控制器，无需逐个改造 31 个 ctl 文件。
		// 用 function_exists 兜底，保证在 runtime.php 未被加载的极个别场景下不致命。
		if (function_exists('csrf_guard')) {
			csrf_guard();
		}

		// AD-4：向模板注入 token。
		// 为什么在构造函数里也注入一次（fetch() 里还有一次）：
		// 项目里大量控制器用的是 `$this->_tpl->display(...)` 而不是
		// `$this->display(...)`，前者直接调 Smarty、绕过了 Control::fetch()，
		// 只在 fetch() 里注入会让这些页面拿不到 token。
		// $this->_tpl 是 tpl::singleton() 返回的全局单例，此处注入对后续
		// 所有模板（含 fetch() 路径）均生效，且两处注入值相同、幂等。
		if (function_exists('csrf_token')) {
			$this->_tpl->assign('csrf_token', csrf_token());
		}

		// 原生 POST 表单的服务端隐藏域（login 页处于 enforce 档，不能依赖 JS 注入）。
		// 与 csrf_token 同步注入：绕过 Control::fetch() 的 $this->_tpl->display() 路径同样可取。
		if (function_exists('csrf_field')) {
			$this->_tpl->assign('csrf_field', csrf_field());
		}

		/* common/head.html 与 common/foot.html 首行即读 $layout_type，只有登录/安装
		 * 模板才会在头部 {{assign}}。其余页面不预置时 Smarty 取到 null，每个页面都会
		 * 产生「Undefined array key layout_type / Attempt to read property value on null」。
		 * 默认空串 = 普通后台布局；登录/安装模板自身的 assign 会覆盖。 */
		$this->_tpl->assign('layout_type', '');
	}

	/**
	 * 控制器构造函数
	 *
	 * 当子类实现自己的控制器析构函数时，必须在析构函数体内最后一行调用： parent::__destruct();
	 */
	public function __destruct()
	{
		global $__core_env;
	}

	/**
	 * 写操作强制 POST。
	 *
	 * 为什么：CSRF 守卫只校验 POST，若删除/重置/重启等有副作用的操作仍可由 GET
	 * 触发，攻击者用 `<img src="…&a=del…">` 就能借受害者会话执行。逐个控制器
	 * 声明比在守卫里猜“哪些 action 会写”更准确，也不会误伤只读 action。
	 */
	protected function require_post()
	{
		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : '';

		if ($method !== 'POST') {
			exit('请求方式错误：该操作必须使用 POST');
		}
	}

	public function assign($tpl_var, $value = null, $nocache = false)
	{
		return $this->_tpl->assign($tpl_var, $value, $nocache);
	}

	public function display($template)
	{
		echo $this->fetch($template);
	}

	public function fetch($template)
	{
		$locale = 'zh_CN';
		$lang = get_lang();

		// $GLOBALS['lang'] 依赖可选的语言包（本仓库未随包发布），缺失时直接
		// 取下标会先报 "Undefined global variable" 再报 "array offset on null"，
		// 每次页面渲染都会触发。先 isset 守卫，行为与 is_array(null)=false 一致。
		if (isset($GLOBALS['lang'][$locale]) && is_array($GLOBALS['lang'][$locale])) {
			$lang = array_merge($lang, $GLOBALS['lang'][$locale]);
		}

		change_to_super();
		$this->_tpl->assign('lang', $lang);

		// AD-4：统一向所有视图注入 CSRF token，视图侧输出
		// <meta name="csrf-token"> 后，common/csrf.js 即可全局接管，
		// 无需逐个表单/逐个 $.post 改造。
		if (function_exists('csrf_token')) {
			$this->_tpl->assign('csrf_token', csrf_token());
		}

		if (function_exists('csrf_field')) {
			$this->_tpl->assign('csrf_field', csrf_field());
		}

		try {
			return $this->_tpl->fetch($template);
		}
		catch (Throwable $e) {
			// PHP 8 下模板 / 类型错误会抛 Error（Throwable），仅捕获 Exception 会让
			// 自定义视图缺失时直接白屏；回退到默认视图目录再试一次。
			$this->_tpl->template_dir = APPLICATON_ROOT . '/view/default';
			return $this->_tpl->fetch($template);
		}
	}

	/**
	 * 错误异常抛出
	 * @param string msg
	 */
	public function __control_exit($msg)
	{
		// PHP 8.4 起 trigger_error(..., E_USER_ERROR) 已弃用；抛 Error 保持致命终止语义。
		throw new Error($msg);
	}

	public function index()
	{
	}

	protected function out_error($errno = 500, $ret = false)
	{
		$ret = is_array($ret) ? $ret : array();
		$ret += array('title' => '', 'content' => '', 'url' => '');
		if ($ret['title'] == '') {
			$ret['title'] = '';
		}

		if ($ret['content'] == '') {
			$ret['content'] = '没有信息';
		}

		if ($ret['url'] == '') {
			$ret['url'] = '?c=user&a=info';
		}

		$this->_tpl->assign('title', $ret['title']);
		$this->_tpl->assign('content', $ret['content']);
		$this->_tpl->assign('url', $ret['url']);
		$this->_tpl->display('error.html');
	}

	protected function out_result($ret = array())
	{
		$ret = is_array($ret) ? $ret : array();
		$ret += array('title' => '', 'content' => '', 'url' => '');
		if ($ret['title'] == '') {
			$ret['title'] = '';
		}

		if ($ret['content'] == '') {
			$ret['content'] = '没有信息';
		}

		if ($ret['url'] == '') {
			$ret['url'] = '?c=user&a=info';
		}

		$this->_tpl->assign('title', $ret['title']);
		$this->_tpl->assign('content', $ret['content']);
		$this->_tpl->assign('url', $ret['url']);
		$this->_tpl->display('error.html');
	}
}


?>