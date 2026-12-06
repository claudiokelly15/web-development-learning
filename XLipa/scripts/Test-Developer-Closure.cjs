// Reuse the existing synthetic-only HTTP helpers without running their main sequence.
const fs=require('node:fs'),path=require('node:path'),Module=require('node:module');
const filename=path.join(__dirname,'Test-Developers.cjs');
const prefix=fs.readFileSync(filename,'utf8').split('async function main(){')[0];
const compiled=new Module(filename);compiled.filename=filename;compiled.paths=Module._nodeModulePaths(__dirname);
compiled._compile(prefix+fs.readFileSync(path.join(__dirname,'developer-closure-body.cjs'),'utf8'),filename);
