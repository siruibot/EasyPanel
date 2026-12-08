<?php
class VhostproductAPI extends API
{
	public function add($arr, $migrate = null)
	{
		if (!is_array($arr)) {
			setLastError('参数错误');
			return false;
		}

		$name = isset($arr['product_name']) ? trim(strval($arr['product_name'])) : '';

		if ($name === '') {
			setLastError('产品名不能为空');
			return false;
		}

		if (isset($arr['cdn']) && $arr['cdn'] == '1') {
			$arr['subdir_flag'] = 1;
			$arr['templete'] = 'html';
			$arr['subtemplete'] = null;
			$arr['db_quota'] = 0;
			$arr['web_quota'] = 0;
		}

		if (daocall('product', 'getProductByName', array($name))) {
			/* 原实现 print_r 把错误文本直接写进响应体：控制器随后 header('Location')
			 * 会因输出已开始而失败，重名时页面停在空白/乱码。错误经 last_error 传递。 */
			setLastError('产品名重复');
			return false;
		}

		if (!daocall('product', 'addProduct', array($arr))) {
			setLastError('插入失败');
			return false;
		}

		return true;
	}

	/**
	 * da.ctl.php
	 * Enter description here ...
	 */
	public function del()
	{
	}
}

?>