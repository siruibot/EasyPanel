<?php
class Container
{
	static private $container = NULL;
	private $objectPool = array();

	private function __construct()
	{
	}

	// PHP 8.0 起禁止静态调用非静态方法（致命 Error）。本方法只访问静态属性
	// self::$container，且 runtime.php 的 newapi/daocall 均以 Container::getinstance()
	// 形式调用，故必须声明为 static；单例语义与调用方兼容性均保持不变。
	public static function getInstance()
	{
		if (self::$container === NULL) {
			self::$container = new Container();
		}

		return self::$container;
	}

	/* 不以引用返回：调用方只读取对象，返回 false 字面量时按引用返回会在
	 * PHP 8 产生「Only variable references should be returned by reference」通知。 */
	private function getObj($className)
	{
		if (isset($this->objectPool[$className])) {
			return $this->objectPool[$className];
		}

		return false;
	}

	private function setObj($className, $classObj)
	{
		$this->objectPool[$className] = $classObj;
	}

	public function newObj($module, $className, $mul_mod)
	{
		$object = false;

		if ($mul_mod) {
			$object = $this->newObject($className);
		}
		else {
			$object = $this->getObj($module . '/' . $className);

			if ($object === false) {
				$object = $this->newObject($className);
				$this->setObj($module . '/' . $className, $object);
			}
		}

		return $object;
	}

	/**
	 * 新建对象
	 */
	private function newObject($className)
	{
		$object = new $className();

		if (!$object) {
			// PHP 8.4 起 trigger_error(..., E_USER_ERROR) 已弃用。
			throw new Error($className . '新建对象错误');
		}

		return $object;
	}
}


?>