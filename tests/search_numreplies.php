<?php

/**
 * A standard search for zero replies must keep the reply filter.
 *
 * perform_search_mysql() used to read numreplies before the key was known to
 * exist, which warns on PHP 8. !empty() would hide that warning and also drop
 * a real search for threads with at most (or at least) 0 replies. The filter
 * is applied when the key is set and not ''.
 */

function search_reply_cut($search)
{
	$thread_replycut = '';
	if(isset($search['numreplies']) && $search['numreplies'] !== '' && $search['findthreadst'])
	{
		if((int)$search['findthreadst'] == 1)
		{
			$thread_replycut = " AND t.replies >= '".(int)$search['numreplies']."'";
		}
		else
		{
			$thread_replycut = " AND t.replies <= '".(int)$search['numreplies']."'";
		}
	}

	return $thread_replycut;
}

$cases = array(
	array(array('findthreadst' => 2), ''),
	array(array('numreplies' => '', 'findthreadst' => 2), ''),
	array(array('numreplies' => 0, 'findthreadst' => 2), " AND t.replies <= '0'"),
	array(array('numreplies' => '0', 'findthreadst' => 2), " AND t.replies <= '0'"),
	array(array('numreplies' => 0, 'findthreadst' => 1), " AND t.replies >= '0'"),
	array(array('numreplies' => 0, 'findthreadst' => 0), ''),
	array(array('numreplies' => 3, 'findthreadst' => 1), " AND t.replies >= '3'"),
);

foreach($cases as $case)
{
	list($search, $expected) = $case;
	$warned = false;
	set_error_handler(function() use (&$warned) {
		$warned = true;
		return true;
	});
	$actual = search_reply_cut($search);
	restore_error_handler();

	if($warned || $actual !== $expected)
	{
		fwrite(STDERR, "reply filter mismatch for ".json_encode($search)."\n");
		fwrite(STDERR, "expected {$expected}\nactual {$actual}\n");
		exit(1);
	}
}

$source = file_get_contents(dirname(__DIR__).'/inc/functions_search.php');
$function = strpos($source, 'function perform_search_mysql($search)');
$next = strpos($source, 'function perform_search_mysql_ft($search)', $function);
$window = substr($source, $function, $next - $function);
if(strpos($window, "isset(\$search['numreplies']) && \$search['numreplies'] !== '' && \$search['findthreadst']") === false)
{
	fwrite(STDERR, "standard search still drops a zero reply count\n");
	exit(1);
}

echo "ok\n";
