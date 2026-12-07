'use strict';
const fs=require('node:fs'),path=require('node:path'),Module=require('node:module');
const file=path.join(__dirname,'Test-Developers.cjs');
const prefix=fs.readFileSync(file,'utf8').split('async function main(){')[0];
const compiled=new Module(file);compiled.filename=file;compiled.paths=Module._nodeModulePaths(__dirname);
compiled._compile(prefix+fs.readFileSync(path.join(__dirname,'r26-four-worker-acceptance.cjs'),'utf8'),file);
