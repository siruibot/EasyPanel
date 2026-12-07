<?php
needRole('admin');
class DnsControl extends Control
{
	public function domainAdd()
	{
		$this->require_post();
		$records = daocall('records', 'recordList', array());

		// DAO 失败返回 false；且原实现把整行记录数组传给 domainAdd(string)，
		// PHP 8 下 trim(array) 直接 TypeError，该「重建全部 zone」入口完全不可用。
		if (!is_array($records)) {
			$records = array();
		}

		$domains = array();

		foreach ($records as $re) {
			$d = (isset($re['domain']) && is_scalar($re['domain'])) ? trim(strval($re['domain'])) : '';
			if ($d !== '') {
				$domains[$d] = true;
			}
		}

		$ok = 0;
		$failed = array();

		foreach (array_keys($domains) as $domain) {
			if (apicall('bind', 'domainAdd', array($domain)) === false) {
				$failed[] = $domain;
			}
			else {
				++$ok;
			}
		}

		header('Content-Type: text/plain; charset=utf-8');
		echo '重建完成：成功 ' . $ok . ' 个域名';

		if ($failed) {
			echo '，失败 ' . count($failed) . ' 个：' . implode(', ', array_slice($failed, 0, 20));
		}

		echo "\n";
	}
}

?>