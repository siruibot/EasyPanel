<?php
/* 数据库升级入口：不再允许匿名 GET 直接触发库结构变更。
   登录流程（admin/control/session.ctl.php login()）在版本不一致时会自动
   执行 upgrade_sql()，这里只需把操作者引导到登录页，登录后即完成升级。 */
header('Location: admin/?c=session&a=loginForm');

?>