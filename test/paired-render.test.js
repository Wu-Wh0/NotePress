'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { renderArticle } = require('../src/article');
const cases = require('../wordpress/tests/fixtures/render-math.json');

test('paired formula fixtures preserve grammar in the existing Obsidian renderer', () => {
  for (const fixture of cases) {
    const result = renderArticle({ source: fixture.markdown, title: 'SIMULATED paired grammar' });
    assert.equal(result.blocked, false, fixture.name);
    assert.equal((result.bodyHtml.match(/<math(?:\s|>)/gu) || []).length, fixture.count, fixture.name);
    if (fixture.contains) assert(result.bodyHtml.includes(fixture.contains), fixture.name);
  }
});
