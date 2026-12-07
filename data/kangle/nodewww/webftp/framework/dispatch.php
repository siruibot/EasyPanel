<?php
function __dispatch_init()
{
	global $__core_env;
	// PHP 8 把数组传给 preg_match() 会抛 TypeError（500），且数组拼进错误消息
	// 还会触发 "Array to string conversion"。请求参数只可能是字符串或数组，
	// 非字符串一律按无效控制器拒绝，避免未认证请求即可打崩入口。
	if (isset($_REQUEST['c']) && !is_string($_REQUEST['c'])) {
		__dispatch_exit('无效的控制器');
	}

	if (isset($_REQUEST['c']) && $_REQUEST['c'] != '') {
		$__core_env['control'] = $_REQUEST['c'];

		if (!preg_match('/^[a-z0-9_-]+$/i', $__core_env['control'])) {
			__dispatch_exit('无效的控制器: ' . $__core_env['control']);
		}

		$__core_env['control'] = str_replace(array('-'), array('/'), $__core_env['control']);
	}
	else if (defined('DEFAULT_CONTROL')) {
		$__core_env['control'] = DEFAULT_CONTROL;
	}
	else {
		__dispatch_exit('未指定默认控制器');
	}

	// 同 c：数组入参在 preg_match() / substr() 上会抛 TypeError。
	if (isset($_REQUEST['a']) && !is_string($_REQUEST['a'])) {
		__dispatch_exit('无效的事件');
	}

	if (isset($_REQUEST['a']) && $_REQUEST['a'] != '') {
		$__core_env['action'] = $_REQUEST['a'];

		if (!preg_match('/^[a-z0-9_]+$/i', $__core_env['action'])) {
			__dispatch_exit('无效的事件 ' . $__core_env['action']);
		}

		if (substr($__core_env['action'], 0, 1) == '_') {
			__dispatch_exit('无效的事件 ' . $__core_env['action']);
			return NULL;
		}
	}
	else {
		$__core_env['action'] = 'index';
	}
}

function check_dispatch($control, $action)
{
}

function __dispatch_start()
{
	global $__core_env;
	$pos = strrpos($__core_env['control'], '/');

	if (false === $pos) {
		$control_name = $__core_env['control'];
	}
	else {
		$control_name = substr($__core_env['control'], $pos + 1, 100);
	}

	load_ctl($__core_env['control']);
	// 形如 `?c=-` 会被转换成 '/'，截取后控制器名为空，落到基类 Control 上；
	// 这类请求没有实际意义，直接拒绝，避免命中基类的空 index。
	if ($control_name === '') {
		__dispatch_exit('无效的控制器');
	}

	$control_name[0] = strtoupper($control_name[0]);
	$class = $control_name . 'Control';

	if (!class_exists($class)) {
		__dispatch_exit($class . '  控制器无效');
	}

	if (substr($__core_env['action'], 0, 1) == '_') {
		__dispatch_exit($class . ' 控制器的 ' . $__core_env['action'] . ' 该事件被禁止访问');
	}

	$inst = new $class();
	// method_exists 对 private / protected 方法同样返回 true，直接调用会抛致命错误，
	// 也等于把内部辅助方法暴露成 URL 入口；is_callable 从类外部判定更严格。
	if ($inst && method_exists($inst, $__core_env['action']) && is_callable(array($inst, $__core_env['action']))) {
		$t_start = microtime_float();
		$func = $__core_env['action'];
		$result = $inst->$func();

		if (!defined('__OUTVIEW__')) {
			$t_end = microtime_float();
			$t_cost = round($t_end - $t_start, 5);
			$stat = array('l' => 'CONTORL', 'c' => $control_name, 'a' => $__core_env['action'], 't' => $t_cost);

			if (!empty($__core_env['out'])) {
				echo json_encode($__core_env['out']);
			}
		}
	}
	else {
		__dispatch_exit($class . ' 控制器的 ' . $__core_env['action'] . ' 事件不存在');
	}

	return $result;
}

function __dispatch_exit($msg)
{
	setLastError($msg);
	exit();
}

function dispatch($control, $action)
{
	global $__core_env;

	$key = $control . ':' . $action;

	if (isset($__core_env[$key]) && $__core_env[$key] == 1) {
		__dispatch_exit('control=' . $control . ' action=' . $action . ' 被重复执行');
		return '';
	}

	$__core_env[$key] = 1;
	$pos = strrpos($control, '/');

	if (false === $pos) {
		$control_name = $control;
	}
	else {
		$control_name = substr($control, $pos + 1, 100);
	}

	if (!preg_match('/^[a-z0-9_-]+$/i', $control)) {
		__dispatch_exit('无效的控制器: ' . $control);
	}

	load_ctl($control);
	$control_name[0] = strtoupper($control_name[0]);
	$class = $control_name . 'Control';

	if (!class_exists($class)) {
		__dispatch_exit($class . '  控制器无效');
	}

	if (substr($action, 0, 1) == '_') {
		__dispatch_exit($class . ' 控制器的 ' . $action . ' 该事件被禁止访问');
	}

	$inst = new $class();
	if ($inst && method_exists($inst, $action) && is_callable(array($inst, $action))) {
		$result = $inst->$action();
	}
	else {
		__dispatch_exit($class . ' 控制器的 ' . $action . ' 事件不存在');
	}

	return $result;
}


?>