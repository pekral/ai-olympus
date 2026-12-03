'use strict';

const {openAttempt} = require('./acceptance-video.cjs');

// The project supplies its installed Playwright Test instance and its complete scenario context options.
module.exports = function acceptanceTest(base, describeAttempt, onEvidence) {
  return base.extend({
    acceptanceAttempt: [async ({browser, video, contextOptions}, use, testInfo) => {
      const options = describeAttempt(testInfo);
      const attempt = await openAttempt(browser, {
        ...options,
        attempt: testInfo.retry,
        video: video === 'retain-on-failure' && options.video !== 'off' ? 'retain-on-failure' : 'off',
        contextOptions: {...contextOptions, ...options.contextOptions},
      });
      try {
        await use(attempt);
      } finally {
        await attempt.finish(testInfo.status, onEvidence);
      }
    }, {timeout: 20000}],
  });
};
