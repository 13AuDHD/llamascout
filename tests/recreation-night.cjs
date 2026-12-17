const assert = require('node:assert/strict');
const source = require('node:fs').readFileSync(__dirname + '/../js/place-campsites.js','utf8');
const night = require('node:vm').runInNewContext('(' + source.slice(source.indexOf('function recreationNight('),
    source.indexOf('const renderBrowser = (')).trim() + ')');
const today = '2027-04-01';
const next = '2027-04-02';
const item = {today, unit:'night',rates:[[today,next,0]],calendar:{[today]:'Available',[next]:'Reserved'}};
assert.equal(night({},item,today,true).price,'$0/night');
assert.equal(night({},item,today,false).status,'N/A');
assert.equal(night({},item,today,true).status,'Available');
const occupied = {occupancy_status:'possibly_occupied'};
assert.equal(night(occupied,item,today,true).status,'Checked in');
assert.equal(night({...occupied,is_closed:true},item,today,true).status,'Closed');
assert.equal(night(occupied,item,next,true).status,'Reserved');
assert.equal(night({}, {...item,unavailable:true,calendar:{}},next,false).status,'Unavailable');
assert.equal(night({}, {...item,calendar:{}},next,false).status,'N/A');
item.rates.push([today,today,2000]);
assert.equal(night({},item,today,true).price,'N/A');
console.log('Recreation date and check-in tests OK');
