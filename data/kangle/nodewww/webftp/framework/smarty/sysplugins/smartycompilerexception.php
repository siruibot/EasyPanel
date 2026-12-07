<?php

/**
 * Smarty compiler exception class
 *
 * @package Smarty
 */
class SmartyCompilerException extends SmartyException
{
    /**
     * @return string
     */
    public function __toString()
    {
        return ' --> Smarty Compiler: ' . $this->message . ' <-- ';
    }

    /* PHP 8 兼容：Exception 基类的 $line 已是 int 类型，子类不允许再声明
       一个无类型的同名属性（会触发 "Type of ...::$line must be int" 致命错误，
       导致模板编译出错时反而看不到真正的错误信息）。改用独立属性保存模板行号。 */

    /**
     * The line number of the template error
     *
     * @type int|null
     */
    public $template_line = null;

    /**
     * The template source snippet relating to the error
     *
     * @type string|null
     */
    public $source = null;

    /**
     * The raw text of the error message
     *
     * @type string|null
     */
    public $desc = null;

    /**
     * The resource identifier or template name
     *
     * @type string|null
     */
    public $template = null;
}
