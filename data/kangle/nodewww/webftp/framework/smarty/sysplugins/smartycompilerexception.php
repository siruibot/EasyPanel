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

    /* PHP 8 å¼å®¹ï¼Exception åºç±»ç $line å·²æ¯ int ç±»åï¼å­ç±»ä¸åè®¸åå£°æ
       ä¸ä¸ªæ ç±»åçååå±æ§ï¼ä¼è§¦å "Type of ...::$line must be int" è´å½éè¯¯ï¼
       å¯¼è´æ¨¡æ¿ç¼è¯åºéæ¶åèçä¸å°çæ­£çéè¯¯ä¿¡æ¯ï¼ãæ¹ç¨ç¬ç«å±æ§ä¿å­æ¨¡æ¿è¡å·ã */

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
