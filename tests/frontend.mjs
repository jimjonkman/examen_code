import assert from 'node:assert/strict';
import {test} from 'node:test';
import makeFeatures from '../public/assets/js/portal-features.js';

// Small DOM surface for testing request scope and post-save browser state.
// Full HTTP/database behavior is covered in integration.php.
class Node {
  constructor(text = '') { this.textContent = text; this.children = []; this.events = {}; this.value = ''; this.isConnected = true; this.style = {setProperty(){}}; this.dataset = {}; }
  append(...nodes) { this.children.push(...nodes); }
  prepend(...nodes) { this.children.unshift(...nodes); }
  replaceChildren(...nodes) { this.children = nodes; }
  addEventListener(name, callback) { this.events[name] = callback; }
  setAttribute() {}
  reset() { this.wasReset = true; }
}
function fixture(role, search = '') {
  globalThis.location = {search};
  globalThis.history = {replaceState(){}};
  globalThis.document = {};
  const nodes = new Map();
  const $ = selector => { if (!nodes.has(selector)) nodes.set(selector,new Node()); return nodes.get(selector); };
  $('#application-filter').value = 'all';
  const requests = [];
  const user = {id:2,role,name:'Test',department:'assembly-technician'};
  const Portal = {session:{user},companyInfo:{id:1},link:(path,params) => path + '?' + new URLSearchParams(params),api:async (path,options = {}) => {
    requests.push({path,options});
    if (path === '/api/admin/companies') return {companies:[{id:1,name:'First'},{id:7,name:'Second'}]};
    if (path.endsWith('/departments')) return {departments:[{code:'assembly-technician',name:'Assembly',is_active:1}]};
    if (path === '/api/applications') return {applications:[{id:12,name:'Applicant',email:'test@example.invalid',department:'assembly-technician',status:'approved'}]};
    if (path === '/api/account/password') return {csrf_token:'rotated-token'};
    if (path === '/api/account/working-hours') return {working_hours:[]};
    return {};
  }};
  const messages = [];
  const features = makeFeatures({Portal,$,el:(tag,className,text) => new Node(text),put:(selector,text) => { $(selector).textContent = text; },icon:() => '',shell(){},requireRole:roles => roles.includes(role),message:(target,text) => messages.push(text),busy(){},empty(){},statusBadge:status => new Node(status),dateText:() => '',timeText:() => '',parseDate:() => new Date(),initials:() => '',choiceLabel:(_,value) => value,populateChoices(){},confirmDialog(){},todayValue:() => '2026-12-22',localDate:() => '2026-12-22',removeAccountDialog(){},employeeHoursEditor:() => new Node(),adminPage(){}});
  return {features,Portal,requests,nodes,$,messages};
}

test('admin applications request the explicitly selected company and display its dossiers',async () => {
  const current = fixture('admin','?view=applications&company_id=7');
  await current.features.employeePage();
  const request = current.requests.find(request => request.path === '/api/applications');
  assert.equal(request.options.params.company_id,7);
  assert.equal(current.$('tbody').children.length,1);
  assert.ok(current.requests.some(request => request.path === '/api/admin/departments' && request.options.params.company_id === 7));
});

test('employee application requests do not accept a company override from the address bar',async () => {
  const current = fixture('employee','?company_id=7');
  await current.features.employeePage();
  const request = current.requests.find(request => request.path === '/api/applications');
  assert.equal(request.options.params.company_id,undefined);
  assert.equal(current.$('tbody').children.length,1);
});

test('changing a password retains the new CSRF token for subsequent saves',async () => {
  const current = fixture('admin');
  const form = current.$('#password-form');
  form.elements = {current_password:{value:'old-password'},password:{value:'a-new-password'},confirmation:{value:'a-new-password'}};
  await current.features.accountPage();
  await form.events.submit({preventDefault(){}});
  assert.equal(current.Portal.session.csrf_token,'rotated-token');
  assert.equal(form.wasReset,true);
});

test('a mismatching password confirmation stays local and sends no mutation',async () => {
  const current = fixture('admin');
  const form = current.$('#password-form');
  form.elements = {current_password:{value:'old-password'},password:{value:'a-new-password'},confirmation:{value:'different-password'}};
  await current.features.accountPage();
  await form.events.submit({preventDefault(){}});
  assert.equal(current.requests.some(request => request.path === '/api/account/password'),false);
  assert.match(current.messages.at(-1),/komen niet overeen/);
});
