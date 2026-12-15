const test = require("node:test");
const assert = require("node:assert/strict");
const {readFileSync} = require("node:fs");
const vm = require("node:vm");
const html = readFileSync("index.html","utf8");
const script = html.match(/<script>([\s\S]+?)<\/script>/)[1];
test("single portfolio with an accessible fallback", () => {
  assert.match(html, /rel="canonical" href="https:\/\/siavash\.tech\/"/);
  assert.ok(html.includes('content="0;url=https://siavash.tech/"'));
  for (const [hash, referrer, target] of [
    ["","",""], ["#lab","","#work"], ["#expertise","","#expertise"],
    ["","https://siavash.tech/","#work"], ["#//example.com","",""]
  ]) {
    let actual;
    vm.runInNewContext(script, {URL, document:{referrer},location:{hash,replace:url=>actual=url}});
    assert.equal(actual,"https://siavash.tech/"+target);
  }
});
test("project demos remain independent", () => {
  for (const page of ["functionly","enveseur","bbwa","databiologics","rmdy","quote","skopenow","startdeliver","email"]) {
    assert.ok(!readFileSync(page+".html","utf8").includes("location.replace(destination.href)"));
  }
});
