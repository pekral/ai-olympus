'use strict';

const fs = require('node:fs');
const path = require('node:path');

// Always load the installed layout. Never evaluate substitutions or expand them twice.
module.exports = function template(kind, fields) {
  if (!['review','qa'].includes(kind)) throw Error('Unknown report type');
  const layout = fs.readFileSync(path.join(__dirname,'artifact-templates',kind+'.md.inc'),'utf8');
  const required = new Set(Object.keys(fields));
  const body = layout.replace(/\{\{([^{}]+)\}\}/g, (_, key) => {
    if (!Object.hasOwn(fields,key)) throw Error('Unknown template field');
    required.delete(key);
    return fields[key];
  });
  if (required.size) throw Error('Incomplete artifact template');
  return body.trimEnd();
};
