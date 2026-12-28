<?php

/**
 * Tests for the z5encrypt disassembler (`-z`). No sample is used: the builder
 * below assembles small, harmless programs for a virtual machine of the same
 * design. Because the programs are ours, each one is also run, both as built
 * and as rewritten, and must behave the same.
 */

use PHPDeobfuscator\Z5\Disassembler;

require_once dirname(__DIR__) . '/vendor/autoload.php';

/** Assembles constants and instructions. */
final class Z5Builder
{
    public string $pool = '';

    private function constant(string $raw): string
    {
        $at = strlen($this->pool);
        $this->pool .= $raw;
        return "\v" . pack('NN', $at, strlen($raw));
    }

    public function int(int $value, string $tag = "\x04"): string
    {
        return $this->constant($tag . $value);
    }

    public function true(string $tag = "\x07"): string
    {
        return $this->constant($tag);
    }

    /** @param string $tag "\x06" for text, "\x09" for a PHP expression (format 2) */
    public function text(string $value, string $tag = "\x06"): string
    {
        $key = "3k\xf1\x02";
        return $this->constant($tag . $key . openssl_encrypt($value, 'AES-128-ECB', $key, OPENSSL_RAW_DATA));
    }

    public function plain(string $value): string
    {
        return $this->constant("\x060" . $value);
    }

    /** @param array<int, array> $program lists of [op, operand...], stored in reverse to shuffle them */
    public function records(array $program, bool $inflated): array
    {
        $count = count($program);
        $out = '';
        foreach (array_reverse($program, true) as $i => $instruction) {
            $payload = '';
            foreach (array_slice($instruction, 1) as $operand) {
                $payload .= pack('N', strlen($operand)) . $operand;
            }
            // Instruction $i is stored at $count - 1 - $i, its successor just before it.
            $next = $count - 2 - $i;
            $out .= pack('NnN', strlen($payload) + 6, $next < 0 ? $count : $next, $instruction[0]) . $payload;
        }
        if ($inflated) {
            return [gzdeflate(pack('nn', 5, $count - 1) . "\tabcd" . $out), $count];
        }
        return ['QUJD' . "\x01" . pack('n', $count - 1) . $out, $count];
    }
}

function z5Quote(string $value): string
{
    return "gzinflate(base64_decode('" . base64_encode(gzdeflate($value)) . "'))";
}

/** Format 2: calls on a stack, the program may replace itself. */
function z5StackMachine(string $name, Z5Builder $b, string $stream, string $extraCase = ''): string
{
    $table = ['pool_' . $name, 'c/N*', 'unpack', 'substr', 'array_key_exists', 'array_pop', 'call_user_func_array', 'new', '__construct', 'na/Nz', 'count', 'is_', 'string', 'strlen'];
    $decrypt = 'if($raw[1]==0){return substr($raw,2);}$n=intval($raw[1]);$k=substr($raw,1,$n+1);'
        . '$p=openssl_decrypt(substr($raw,$n+2),"AES-128-ECB",$k,OPENSSL_RAW_DATA);return $raw[0]==="\x06"?$p:eval("return {$p};");';
    $d = static fn(int $n): string => '($S[' . $n . ']===""?"":($t[4]($S[' . $n . '],$R)?$R[$S[' . $n . ']]:((($q=$t[2]($t[1],$S[' . $n . ']))||1)?((($w=$t[3]($t[0](),$q[1],$q[2]))||1)?'
        . '((($q=$w[0])&&($q==="\x06"||$q==="\x09"))?((($raw=$w)||1)?eval($dec):""):($q==="\x04"?(int)$t[3]($w,1):($q==="\x05"?(double)$t[3]($w,1):($q==="\x07"?true:($q==="\x08"?false:NULL))))):NULL):NULL)))';
    $call = 'if($hush){$v=@$t[6]($c[0],$c[1]);}else{$v=$t[6]($c[0],$c[1]);}if($S[1]!==\'\'){$R[$S[1]]=$v;}';
    $cases = [
        1 => '$x=' . $d(2) . ';$R[$S[1]]=&${$x};break;',
        2 => 'if($t[10]($S)>4){$R[$S[1]]=$R[$S[2]]=' . $d(3) . ';}else{$R[$S[1]]=' . $d(2) . ';}break;',
        3 => '$K[]=array(' . $d(2) . ',array());$depth++;break;',
        4 => '$K[$depth-1][1][]=' . $d(1) . ';break;',
        5 => '$c=$t[5]($K);$depth--;if(isset($c[2])){if($c[2][0]===$t[7]){$rc=new ReflectionClass($c[0]);if($rc->hasMethod($t[8])){if($hush){$ob=@$rc->newInstanceArgs($c[1]);}else{$ob=$rc->newInstanceArgs($c[1]);}}'
            . 'else{if($hush){$ob=@$rc->newInstance();}else{$ob=$rc->newInstance();}}$R[$c[2][1]]=$ob;}}else{' . $call . '}break;',
        6 => 'echo ' . $d(1) . ';break;',
        7 => '$pc=(bool)' . $d(1) . '?$pc:' . $d(2) . '-1;break;',
        8 => '$R[$S[1]]=' . $d(2) . '<' . $d(3) . ';break;',
        9 => '$R[$S[1]]=' . $d(2) . '.' . $d(3) . ';break;',
        10 => '$R[$S[1]]=' . $d(2) . '+' . $d(3) . ';break;',
        11 => '$ret=' . $d(1) . ';$pc=$end;break;',
        12 => '$hush=true;break;',
        13 => '$hush=false;break;',
        14 => '$x=$R[$S[1]];$pc=($x?$R[$S[2]]:$R[$S[3]])-1;break;',
        15 => 'if($S[1]===""){$ob=$this;}else{$ob=' . $d(1) . ';}$K[]=array(array($ob,' . $d(2) . '),array());$depth++;break;',
        16 => '$x=' . $d(2) . ';if($x===\'\'){$x=__CLASS__;}$K[]=array($x,array(),array($t[7],$S[1]));$depth++;break;',
        17 => 'break;',
        18 => '$R[$S[1]]=' . $d(2) . '-' . $d(3) . ';break;',
        19 => '$x=$t[11].$types[$t[3]($S[4],2)];$R[$S[1]]=$x(' . $d(2) . ');break;',
        20 => 'unset($R[$S[1]]);break;',
    ];
    $switch = '';
    foreach ($cases as $op => $body) {
        $switch .= "case $op:$body";
    }
    return 'function pool_' . $name . '(){static $a=NULL;if($a===NULL){$a=' . z5Quote($b->pool) . ';}return $a;}' . "\n"
        . 'function ' . $name . '(){$code=' . z5Quote($stream) . ';$t=eval(' . z5Quote('return ' . var_export($table, true) . ';') . ');'
        . '$types=array($t[13],$t[12]);$run=true;while($run){$run=false;$I=array();$at=strpos($code,"\x01");$body=$t[3]($code,$at+3);$q=$t[2]("n",$t[3]($code,$at+1,2));$pc=$q[1];$q=0;'
        . 'while($q<strlen($body)){$at=$t[2]("N",$t[3]($body,$q,4));$w=$t[2]($t[9],$t[3]($body,$q+4,6));$w[\'s\']=$t[3]($body,$q+10,$at[1]-6);$n=0;$o=array(\'\');'
        . 'while($n<strlen($w[\'s\'])){$l=$t[2]("N",$t[3]($w[\'s\'],$n,4));$o[]=$l[1]>0?$t[3]($w[\'s\'],$n+4,$l[1]):\'\';$n+=$l[1]+4;}$w[\'s\']=$o;$I[]=$w;$q+=$at[1]+4;}'
        . '$dec=' . var_export($decrypt, true) . ';$R=array();$K=array();$depth=0;$hush=false;$ret=null;$end=$t[10]($I);'
        . 'while($pc<$end){$i=$I[$pc];$S=$i[\'s\'];$op=$i[\'z\'];$pc=$i[\'a\'];switch($op){' . $switch . $extraCase . '}}unset($R);}return $ret;}' . "\n";
}

/** Format 1: calls through registers, bytecode read through a stream, other tags. */
function z5RegisterMachine(string $name, Z5Builder $b, string $stream): string
{
    $table = ['pool_' . $name, 'c/N*', 'unpack', 'substr', 'call_user_func_array', 'count', 'Nk/na/Nz', 'fread', 'ord', 'is_numeric', 'n*', 'is_array', 'is_string', 'is_null', 'strtoupper', 'constant', 'defined', 'PHP_VERSION_ID', 'str_replace'];
    $decrypt = 'if($raw[0]==0)return substr($raw,1);$n=intval($raw[0]);$k=substr($raw,0,$n+1);return openssl_decrypt(substr($raw,$n+1),"AES-128-ECB",$k,1);';
    $d = static fn(int $n): string => '($S[' . $n . ']===""?"":($S[' . $n . '][0]==="\x00"?(isset($R[$S[' . $n . '][1]])?$R[$S[' . $n . '][1]]:null):((($q=$S[' . $n . '][0])&&$q==="\x05"||$q==="\x03")?'
        . '((($raw=$S[' . $n . '][1])&&($raw=eval($dec))||1)?($q==="\x05"?$raw:eval("return {$raw};")):""):($q==="\x01"?$S[' . $n . '][1]:NULL))))';
    $guard = 'if(!isset($R[$x])||!$t[11]($R[$x])&&!$t[12]($R[$x])&&!$R[$x] instanceof ArrayAccess){$R[$x]=array();}';
    $cases = [
        1 => '$x=' . $d(2) . ';if(!isset($GLOBALS[$x])){$GLOBALS[$x]=null;}$R[$S[1][1]]=&$GLOBALS[$x];break;',
        2 => '$R[$S[1][1]]=' . $d(2) . ';break;',
        3 => '$R[$S[1][1]]=array();break;',
        4 => '$R[$S[1][1]][]=&$R[$S[2][1]];break;',
        5 => '$x=' . $d(2) . ';if($hush){$v=@$t[4]($x,$R[$S[1][1]]);}else{$v=$t[4]($x,$R[$S[1][1]]);}if($S[3]!==\'\'){$R[$S[3][1]]=$v;}break;',
        6 => 'echo ' . $d(1) . ';break;',
        7 => '$pc=(bool)' . $d(1) . '?' . $d(2) . '-1:$pc;break;',
        8 => '$R[$S[1][1]]=array();if($S[3]!==\'\'){$R[$S[1][1]][' . $d(3) . ']=' . $d(2) . ';}else{$R[$S[1][1]][]=' . $d(2) . ';}break;',
        9 => '$x=$S[2][1];' . $guard . '$x=' . $d(2) . ';$R[$S[1][1]]=$x[' . $d(3) . '];break;',
        10 => '$x=$R[$S[1][1]];switch($t[5]($x)){case 0:$v=$t[14]();break;case 1:$v=$t[14]($x[0]);break;}if($S[2]!==\'\'){$R[$S[2][1]]=$v;}break;',
        11 => '$ret=' . $d(1) . ';$pc=$end;break;',
        12 => '$x=' . $d(2) . ';if(${$x}===null){$R[$S[1][1]]=' . $d(3) . ';}else{$R[$S[1][1]]=&${$x};}break;',
        13 => '$x=&$R[$S[2][1]];if($t[13]($x)){$R[$S[1][1]]=!(' . $d(4) . '==1);}else{$R[$S[1][1]]=' . $d(4) . '==1?isset($x[' . $d(3) . ']):empty($x[' . $d(3) . ']);}unset($x);break;',
        14 => '$R[$S[1][1]]=' . $d(2) . '.' . $d(3) . ';break;',
        15 => '$x=' . $d(2) . ';if($x instanceof Iterator){$R[$S[1][1]]=array($x,null,null,0,$S[3],\'i\');}else{$R[$S[1][1]]=array($x,array_keys($x),null,0,$S[3],\'a\');}break;',
        16 => '$x=' . $d(1) . ';$it=&$R[$S[2][1]];$vals=&$it[0];$keys=&$it[1];if($it[3]>=$t[5]($vals)){$pc=$it[4][1]-1;}else{if($x){$R[$S[4][1]]=$keys[$it[3]];}$R[$S[3][1]]=$vals[$keys[$it[3]]];$it[3]++;}unset($vals);unset($keys);unset($it);break;',
        17 => '$x=&$R[$S[1][1]];if($S[2]===\'\'){$y=$t[12]($x)?strlen($x):($t[11]($x)?$t[5]($x):0);}else{$y=' . $d(2) . ';}$x[$y]=' . $d(3) . ';unset($x);break;',
        18 => '$x=' . $d(4) . ';if($S[3]===""){$ob=$this;}else{$ob=' . $d(3) . ';}$R[$S[1][1]]=array();$R[$S[2][1]]=array($ob,$x);break;',
        19 => '$hush=true;break;',
        20 => '$x=' . $d(3) . ';if($t[16]($x)){$R[$S[1][1]]=$t[15]($x);}elseif($t[16]($t[17])&&PHP_VERSION_ID>=50300){$y=$t[18](__NAMESPACE__,\'\',$x);$R[$S[1][1]]=$t[16]($y)?$t[15]($y):$x;}else{$R[$S[1][1]]=$x;}break;',
    ];
    $switch = '';
    foreach ($cases as $op => $body) {
        $switch .= "case $op:$body";
    }
    return 'function &pool_' . $name . '(){static $a=NULL;if($a===NULL){$a=' . z5Quote($b->pool) . ';}return $a;}' . "\n"
        . 'function ' . $name . '($arg=null){$code=base64_decode(\'' . base64_encode($stream) . '\');$t=eval(' . z5Quote('return ' . var_export($table, true) . ';') . ');'
        . '$run=true;while($run){$run=false;$I=array();$h=fopen(\'php://filter/read=zlib.inflate/resource=php://memory\',\'r+\');fputs($h,$code);rewind($h);$q=$t[2]($t[10],$t[7]($h,4));$pc=$q[2];fgetc($h);$t[7]($h,$q[1]-1);'
        . 'while(true){$q=$t[7]($h,10);if($q===\'\'||$q===false){break;}$w=$t[2]($t[6],$q);$l=$w[\'k\'];$o=array(\'\');$n=6;while($n<$l){$z=$t[2]("N",$t[7]($h,4));$v=$z[1]>0?$t[7]($h,$z[1]):\'\';if($v!==\'\'){'
        . 'if($v[0]==="\v"){$v=$t[2]($t[1],$v);$v=$t[3]($t[0](),$v[1],$v[2]);}'
        . 'if($v[0]==="\x06"){$v=array("\x01",(int)$t[3]($v,1));}elseif($v[0]==="\x04"){$v=array("\x01",true);}elseif($v[0]==="\t"){$v=array("\x01",false);}elseif($v[0]==="\x08"){$v=array("\x01",(double)$t[3]($v,1));}'
        . 'elseif($t[8]($v)<=12){$v=array($v[0],$t[3]($v,1));}elseif($t[9]($v)){$v=array("\x00",(int)$v);}else{$v=array("\x00",$v);}}$n+=$z[1]+4;$o[]=$v;}$w[\'s\']=$o;$I[]=$w;}'
        . '$dec=' . var_export($decrypt, true) . ';$R=array();$hush=false;$ret=null;$end=$t[5]($I);'
        . 'while($pc<$end){$i=$I[$pc];$S=$i[\'s\'];$op=$i[\'z\'];$pc=$i[\'a\'];switch($op){' . $switch . '}}unset($R);}return $ret;}' . "\n";
}

/** @return array<string, bool> results by name, for test.php */
return (static function (): array {
$results = [];
$check = static function (string $label, bool $ok, string $detail = '') use (&$results): void {
    $label = "z5-disassembler.php: $label";
    $results[$label] = $ok && ($results[$label] ?? true);
    if (!$ok) {
        fwrite(STDERR, "$label failed\n" . ($detail === '' ? '' : "$detail\n"));
    }
};
set_error_handler(static function ($no, $message, $file, $line) use ($check): bool {
    if (error_reporting() & $no) {
        $check("no diagnostics ($message at $file:$line)", false);
    }
    return true;
});

/** Run our own program in a new process, from a file because it may read itself. */
$run = static function (string $source, string $call): string {
    $file = tempnam(sys_get_temp_dir(), 'z5t');
    file_put_contents($file, $source . $call);
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=8191 ' . escapeshellarg($file) . ' 2>&1', $lines);
    unlink($file);
    return implode("\n", $lines);
};
/** Both sources must print the expected text. */
$same = static function (string $label, string $built, ?string $rewritten, string $call, string $expected) use ($run, $check): void {
    $check("$label is recognised", $rewritten !== null);
    if ($rewritten === null) {
        return;
    }
    $got = $run($built, $call);
    $check("$label: the built program prints the expected text", $got === $expected, "got: $got");
    $got = $run($rewritten, $call);
    $check("$label: the rewritten program prints the same", $got === $expected, "got: $got\n$rewritten");
    $check("$label: the machine is gone", !str_contains($rewritten, 'switch') && !str_contains($rewritten, 'unpack'), $rewritten);
};

// --- Stack machine: calls, a loop, objects, a PHP constant -----------------
$b = new Z5Builder();
// Instruction n is stored at COUNT - 1 - n; jump targets are stored index + 1.
$count = 31;
$to = static fn(int $n): int => $count - $n;
$program = [
    [1, '5', $b->text('name')],
    [2, '5', $b->text('abc')],
    [2, '7', $b->int(0)],
    // 3: while ($r7 < 2) {
    [8, '8', '7', $b->int(2)],
    [7, '8', $b->int($to(13))],
    [3, '', $b->text('strtoupper')],
    [4, '5'],
    [5, '9'],
    [9, '9', '9', $b->plain("\n")],
    [6, '9'],
    [10, '7', '7', $b->int(1)],
    [2, '12', $b->int($to(3))],
    [14, '8', '12', '12'],
    // 13: objects and nested calls
    [16, '10', $b->text('ArrayObject')],
    [3, '', $b->text('explode')],
    [4, $b->text(',')],
    [4, $b->text('x,y,z')],
    [5, '11'],
    [4, '11'],
    [5, ''],
    [15, '10', $b->text('count')],
    [5, '11'],
    [6, '11'],
    [6, $b->text('PHP_INT_SIZE > 1', "\x09")],
    [12],
    [3, '', $b->text('intval')],
    [4, $b->text('42')],
    [5, '13'],
    [13],
    [19, '14', '5', '', 'is1'],
    [11, '13'],
];
$check('the program has the expected length', count($program) === $count);
[$stream] = $b->records($program, false);
$built = "<?php\n" . z5StackMachine('demo', $b, $stream);
$disassembler = new Disassembler();
$rewritten = $disassembler->rewrite($built);
$same('stack machine', $built, $rewritten, 'echo "|", demo();', "|ABC\nABC\n3142");
foreach (['strtoupper($name)', "new \\ArrayObject(explode(',', 'x,y,z'))", '->count()', '@\intval(', 'PHP_INT_SIZE > 1', 'is_string($name)'] as $part) {
    $check("stack machine shows $part", str_contains(str_replace('\\', '', (string) $rewritten), str_replace('\\', '', $part)), (string) $rewritten);
}
$check('a finished file has no notes', $disassembler->notes() === [], implode("\n", $disassembler->notes()));

// --- Every jump goes through one instruction that reads its target -----------
$b = new Z5Builder();
$to = static fn(int $n): int => 12 - $n;
[$stream] = $b->records([
    [2, '1', $b->int(1)], [2, '2', $b->int($to(4))], [2, '3', $b->int(0)], [7, $b->int(0), $b->int($to(9))],
    [6, $b->text('one')],
    [2, '1', $b->int(0)], [2, '2', $b->int(0)], [2, '3', $b->int($to(10))], [7, $b->int(0), $b->int($to(9))],
    [14, '1', '2', '3'],
    [6, $b->text('two')],
    [11, $b->int(3)],
], false);
$built = "<?php\n" . z5StackMachine('flat', $b, $stream);
$rewritten = $disassembler->rewrite($built);
$same('one jump for all', $built, $rewritten, 'echo flat();', 'onetwo3');
$check('hidden jumps are gone', !str_contains((string) $rewritten, 'goto') && !str_contains((string) $rewritten, '$r'), (string) $rewritten);

// --- `return` through the machine's own variables ---------------------------
$b = new Z5Builder();
[$stream] = $b->records([
    [1, '1', $b->text('ret')], [1, '2', $b->text('pc')], [1, '3', $b->text('end')],
    [2, '5', $b->text('early')],
    [2, '1', '5'], [2, '5', $b->text('late')], [2, '2', '3'],
    [2, '1', $b->int(0)], [6, $b->text('never')],
], false);
$built = "<?php\n" . z5StackMachine('early', $b, $stream);
$rewritten = $disassembler->rewrite($built);
$same('return by name', $built, $rewritten, 'echo early();', 'early');
$check('code after the return is dropped', !str_contains((string) $rewritten, 'never'), (string) $rewritten);

// --- A program unlocked by a first one that reads its own file -----
$b = new Z5Builder();
[$inner] = $b->records([[6, $b->text('second stage')], [11, $b->int(7)]], false);
$hmac = random_bytes(32);
$iv = random_bytes(16);
$secret = '#cipher#';
$build = static function (string $cipher) use ($b, $hmac, $iv): string {
    $b = clone $b;
    $first = [
        [1, '1', $b->text('code')],
        [1, '2', $b->text('run')],
        [16, '3', $b->text('ReflectionFunction')], [4, $b->text('locked')], [5, ''],
        [15, '3', $b->text('getFileName')], [5, '4'],
        [3, '', $b->text('file')], [4, '4'], [5, '4'],
        [15, '3', $b->text('getStartLine')], [5, '5'],
        [18, '5', '5', $b->int(1)],
        [15, '3', $b->text('getEndLine')], [5, '6'],
        [18, '6', '6', '5'],
        [3, '', $b->text('array_slice')], [4, '4'], [4, '5'], [4, '6'], [5, '4'],
        [3, '', $b->text('implode')], [4, $b->plain('')], [4, '4'], [5, '4'],
        [3, '', $b->text('trim')], [4, '4'], [5, '4'],
        [3, '', $b->text('strpos')], [4, '4'], [4, $b->text('));')], [5, '7'],
        [3, '', $b->text('substr')], [4, '4'], [4, '7'], [5, '4'],
        [3, '', $b->text('hash_hmac')], [4, $b->text('sha1')], [4, '4'], [4, $b->text($hmac)], [5, '4'],
        [3, '', $b->text('str_rot13')], [4, '4'], [5, '4'],
        [3, '', $b->text('openssl_decrypt')], [4, $b->text($cipher)], [4, $b->text('aes-256-cbc')], [4, '4'], [4, $b->int(1)], [4, $b->text($iv)], [5, '4'],
        [3, '', $b->text('gzinflate')], [4, '4'], [5, '4'],
        [2, '2', $b->true()],
        [2, '1', '4'],
    ];
    [$stream] = $b->records($first, false);
    return "<?php\n" . z5StackMachine('locked', $b, $stream);
};
// The key depends on the source after the first `));`, which the ciphertext does not change.
$keyOf = static function (string $source) use ($hmac): string {
    $line = trim(file('data:;base64,' . base64_encode($source))[2]);
    return str_rot13(hash_hmac('sha1', substr($line, strpos($line, '));')), $hmac));
};
$packed = gzdeflate($inner);
$cipher = openssl_encrypt($packed, 'aes-256-cbc', $keyOf($build(str_repeat('x', 16))), OPENSSL_RAW_DATA, $iv);
$built = $build($cipher);
$rewritten = $disassembler->rewrite($built);
$same('second program', $built, $rewritten, 'echo locked();', 'second stage7');
$check('the unlocking code is not shown as the program', !str_contains((string) $rewritten, 'hash_hmac'));
// Reformatting the sample changes the key: show the first program and say so.
$changed = $disassembler->rewrite(str_replace('return $ret;', 'return  $ret;', $built));
$check('a changed file still shows its first program', $changed !== null && str_contains($changed, 'hash_hmac'));
$check('a changed file is reported', count($disassembler->notes()) === 1, implode("\n", $disassembler->notes()));

// --- Register machine ------------------------------------------------------
$b = new Z5Builder();
$text = static fn(string $s): string => $b->text($s, "\x05");
$int = static fn(int $n): string => $b->int($n, "\x06");
$count = 37;
$program = [
    [12, '1', $text('arg'), $text('none')],
    [1, '2', $text('shared')],
    [3, '3'], [4, '3', '1'], [5, '3', $text('strrev'), '4'],
    [14, '2', '4', $text('!')],
    [6, '2'],
    [8, '5', $int(5), $int(0)],
    [17, '5', '', $int(6)],
    [9, '6', '5', $int(0)],
    [6, '6'],
    [13, '7', '5', $text('zz'), $int(1)],
    [7, '7', $int($count - 14)],
    [6, $text(' unset ')],
    // 14: foreach
    [15, '8', '5', $int($count - 19)],
    [16, $b->true("\x04"), '8', '9', '10'],
    [6, '10'], [6, '9'],
    [7, $b->true("\x04"), $int($count - 15)],
    // 19: calls
    [3, '3'], [4, '3', '1'], [10, '3', '4'], [6, '4'],
    // 23: a static call, then a method of what it returned
    [2, '13', $text('Y')], [2, '14', $text('2001')],
    [18, '3', '11', $text('DateTime'), $text('createFromFormat')], [4, '3', '13'], [4, '3', '14'], [19], [5, '3', '11', '12'],
    [18, '3', '11', '12', $text('format')], [4, '3', '13'], [5, '3', '11', '4'], [6, '4'],
    // 34: a constant
    [20, '15', '', $text('PHP_INT_SIZE')], [6, '15'],
    [11, $int(9)],
];
$check('the register program has the expected length', count($program) === $count, count($program) . ' instructions');
[$stream] = $b->records($program, true);
$built = "<?php\n" . z5RegisterMachine('regs', $b, $stream);
$rewritten = $disassembler->rewrite($built);
$same('register machine', $built, $rewritten, 'echo regs("abc"), "|", $shared;', 'cba!5 unset 0516ABC2001' . PHP_INT_SIZE . '9|cba!');
foreach (['strrev($arg)', 'global $shared;', 'isset($r5["zz"])', '$r5[] = 6;', 'strtoupper($arg)', 'DateTime::createFromFormat(', 'PHP_INT_SIZE', 'return 9;'] as $part) {
    $check("register machine shows $part", str_contains(str_replace(["'", '\\'], ['"', ''], (string) $rewritten), $part), (string) $rewritten);
}

// --- A call may write to its arguments --------------------------------------
$b = new Z5Builder();
[$stream] = $b->records([
    [2, '1', $b->text('12abc', "\x05")], [2, '2', $b->text('integer', "\x05")],
    [3, '3'], [4, '3', '1'], [4, '3', '2'], [5, '3', $b->text('settype', "\x05"), ''],
    [14, '4', '1', $b->text('!', "\x05")], [6, '4'], [11, $b->int(1, "\x06")],
], true);
$built = "<?php\n" . z5RegisterMachine('byref', $b, $stream);
$rewritten = $disassembler->rewrite($built);
$check('argument written by a call: notes', $disassembler->notes() === [], implode("\n", $disassembler->notes()));
$same('argument written by a call', $built, $rewritten, 'echo byref();', '12!1');

$b = new Z5Builder();
[$stream] = $b->records([
    [2, '1', $b->text('12abc', "\x05")], [2, '2', $b->text('integer', "\x05")],
    [3, '3'], [4, '3', '1'], [4, '3', '2'], [2, '1', $b->text('abc', "\x05")], [5, '3', $b->text('settype', "\x05"), ''],
    [7, '1', $b->int(1, "\x06")], [6, $b->text('zero', "\x05")], [11, $b->int(1, "\x06")],
], true);
$built = "<?php\n" . z5RegisterMachine('later', $b, $stream);
$same('argument set again before the call', $built, $disassembler->rewrite($built), 'echo later();', 'zero1');

$b = new Z5Builder();
[$stream] = $b->records([
    [12, '1', $b->text('arg', "\x05"), $b->text('none', "\x05")],
    [3, '3'], [4, '3', '1'], [9, '6', '3', $b->int(0, "\x06")], [6, '6'], [11, $b->int(1, "\x06")],
], true);
$built = "<?php\n" . z5RegisterMachine('first', $b, $stream);
$rewritten = $disassembler->rewrite($built);
$same('first argument', $built, $rewritten, 'echo first("a"), first();', 'a1none1');
$check('an argument read by position is shown in place', str_contains((string) $rewritten, 'echo $arg;'), (string) $rewritten);

// --- What it does not understand stays as written --------------------------
$check('ordinary code is not touched', $disassembler->rewrite('<?php function f($a) { switch ($a) { case 1: return 2; } }') === null && $disassembler->notes() === []);
$check('code that does not parse is not touched', $disassembler->rewrite('<?php function (') === null);
$b = new Z5Builder();
[$stream] = $b->records([[99, '1'], [6, $b->text('x')]], false);
$built = "<?php\n" . z5StackMachine('odd', $b, $stream, 'case 99:$pc=strlen($S[1])*$depth;break;');
$check('an unknown jump leaves the machine as written', $disassembler->rewrite($built) === null);
$check('an unknown jump is reported', count($disassembler->notes()) === 1);
$b = new Z5Builder();
[$stream] = $b->records([[6, $b->text('x')], [6, $b->text('y')]], false);
$cuts = array_map(static fn(int $length) => substr($stream, 0, $length), [7, 12, 20, strlen($stream) - 3]);
foreach ([...$cuts, 'QUJD' . "\x01\0\0" . str_repeat("\xff", 64)] as $bytes) {
    $check('malformed bytecode is refused', $disassembler->rewrite("<?php\n" . z5StackMachine('cut', $b, $bytes)) === null);
    $check('malformed bytecode is reported', count($disassembler->notes()) === 1);
}


// The same for the other format, cut at every kind of place.
$b = new Z5Builder();
[$stream] = $b->records([[15, '8', '5', $b->int(1, "\x06")], [16, $b->true("\x04"), '8', '9', '10'], [1, '2', $b->text('g', "\x05")], [11, $b->int(9, "\x06")]], true);
foreach ([...range(0, strlen($stream) - 1, 5), -1] as $length) {
    $bytes = $length < 0 ? str_repeat("\xff", 64) : substr($stream, 0, $length);
    $rewritten = $disassembler->rewrite("<?php\n" . z5RegisterMachine('cut', $b, $bytes));
    $check('cut register bytecode is refused or is still PHP', $rewritten === null || token_get_all($rewritten, TOKEN_PARSE) !== [], (string) $rewritten);
}

// --- Programs made to use up time or memory --------------------------------
$b = new Z5Builder();
$program = [[1, '900', $b->text('g')]];
for ($i = 1; $i <= 100; $i++) {
    $program[] = [2, (string) $i, $b->int(7)];
}
for ($i = 1; $i < 100; $i++) {
    $program[] = [2, (string) $i, (string) ($i + 1)]; // each pass finds out about one more register
}
$program[] = [2, '100', $b->int(8)];
$program[] = [7, '900', $b->int(count($program) + 2 - 101)];
$program[] = [11, $b->int(3)];
[$stream] = $b->records($program, false);
$check('a slow program is given up', $disassembler->rewrite("<?php\n" . z5StackMachine('slow', $b, $stream)) === null);
// The reason, not the time it took: that depends on the computer.
$check('the limit on steps stops it', str_contains(implode($disassembler->notes()), 'too many steps'), implode("\n", $disassembler->notes()));

$parser = (new \PhpParser\ParserFactory())->create(\PhpParser\ParserFactory::PREFER_PHP7);
$unlock = static function (string $code) use ($parser): ?string {
    $function = $parser->parse("<?php function f() { $code }")[0];
    return (new \PHPDeobfuscator\Z5\Unlocker('', $function))->unlock($function->stmts, 'out');
};
$check('the calculator computes', $unlock('$x = str_replace("a", "bc", "aa"); $out = $x . "!";') === 'bcbc!');
$check('the calculator joins', $unlock('$out = implode("-", array_slice(array("a", "b", "c"), 1));') === 'b-c');
$long = str_repeat('a', 5000);
$check('the calculator refuses huge replacements', $unlock("\$x = '$long'; \$y = str_replace('a', \$x, \$x); \$out = str_replace('a', \$y, \$y);") === null);
$check('the calculator refuses huge joins', $unlock("\$x = str_replace('a', '$long', '$long'); \$out = implode(\$x, array(" . str_repeat('$x, ', 60) . '$x));') === null);

// --- The command line ------------------------------------------------------
$b = new Z5Builder();
[$stream] = $b->records([[3, '', $b->text('system')], [4, $b->text('id')], [5, ''], [11, $b->int(1)]], false);
$file = tempnam(sys_get_temp_dir(), 'z5t');
file_put_contents($file, "<?php\n" . z5StackMachine('hidden', $b, $stream));
$cli = static function (string $flags, string $php = '') use ($file): string {
    // index.php loads vendor/autoload.php from the current directory.
    exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . escapeshellarg(PHP_BINARY) . " $php index.php" . ' -f ' . escapeshellarg($file) . " $flags 2>&1", $lines);
    return implode("\n", $lines);
};
$check('-z shows the hidden call', str_contains($cli('-z'), "system('id')") || str_contains($cli('-z'), 'system("id")'), $cli('-z'));
$check('-z -a reports the hidden call', str_contains($cli('-z -a'), 'os_exec'), $cli('-z -a'));
$check('without -z the machine stays', str_contains($cli(''), 'switch'));
$output = $cli('-z', '-d disable_functions=openssl_decrypt');
$check('without openssl the machine stays, with a reason', str_contains($output, 'needs the openssl extension') && str_contains($output, 'switch'), $output);
unlink($file);

restore_error_handler();
return $results;
})();
