// php -l 대용 (이 PC엔 PHP가 없다). bookfinder/tools/phpcheck.cjs 를 가져와 고친 것.
//   node tools/phpcheck.cjs
// 1) 주석·문자열을 지운 뒤 괄호 짝을 본다
// 2) NAS의 PHP 7.4에 없는 문법·함수, 꺼져 있을 수 있는 확장(mbstring, ctype)을 찾는다
const fs = require("fs");
const path = require("path");

const file = path.resolve(__dirname, "..", "web", "api.php");
const src = fs.readFileSync(file, "utf8");
const keepLines = (m) => "  " + m.replace(/[^\n]/g, ""); // 줄 번호가 밀리지 않게 개행만 남긴다

// 순서가 중요하다: 문자열을 먼저 지워야 'https://...' 안의 //가 주석으로 오인되지 않는다
const s = src
  .replace(/\/\*[\s\S]*?\*\//g, keepLines)
  .replace(/'(?:\\.|[^'\\])*'/g, "''")
  .replace(/"(?:\\.|[^"\\])*"/g, '""')
  .replace(/\/\/[^\n]*/g, " ");

const stack = [], pair = { "}": "{", ")": "(", "]": "[" };
let line = 1, bad = null;
for (const ch of s) {
  if (ch === "\n") line++;
  if ("{([".includes(ch)) stack.push([ch, line]);
  else if ("})]".includes(ch)) {
    const t = stack.pop();
    if (!t || t[0] !== pair[ch]) { bad = `${line}줄에서 ${ch} 짝이 안 맞음`; break; }
  }
}
if (!bad && stack.length) bad = `${stack[stack.length - 1][1]}줄의 ${stack[stack.length - 1][0]} 가 안 닫힘`;

const banned = [
  [/\bstr_(contains|starts_with|ends_with)\s*\(/, "PHP 8 함수"],
  [/\bmatch\s*\(/, "PHP 8 match"],
  [/\?->/, "PHP 8 nullsafe"],
  [/\bmb_\w+\s*\(/, "mbstring (꺼져 있을 수 있음)"],
  [/\bctype_\w+\s*\(/, "ctype (꺼져 있을 수 있음)"],
  [/(?<![$\w])fn\s*\(/,"화살표 함수는 7.4부터 되지만 일관성을 위해 function 사용"],
  [/\b(readonly|enum)\s+/, "PHP 8.1 문법"],
];
const warn = [];
s.split("\n").forEach((ln, i) => {
  for (const [re, why] of banned) if (re.test(ln)) warn.push(`${i + 1}줄: ${why} — ${ln.trim().slice(0, 70)}`);
});

console.log(bad ? "FAIL: " + bad : `괄호 짝 OK (${line}줄)`);
console.log(warn.length ? "WARN:\n  " + warn.join("\n  ") : "PHP 7.4 호환 검사 OK");
console.log("정의된 함수:", [...src.matchAll(/^function\s+(\w+)/gm)].map((m) => m[1]).join(", "));
console.log("API 동작:", [...src.matchAll(/\$a === '([a-z]+)'/g)].map((m) => m[1]).filter((v, i, a) => a.indexOf(v) === i).join(", "));
process.exit(bad ? 1 : 0);
