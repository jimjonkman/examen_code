import assert from 'node:assert/strict';
import {test} from 'node:test';
import {configureApplicationDepartment} from '../public/assets/js/application-department.js';

// Test the actual form binding without a browser or network. The HTTP suite checks
// the same department boundary independently on the server.
class Element {
  constructor(tag, className = '', text) {
    this.tagName = tag;
    this.className = className;
    this.textContent = text;
    this.children = [];
    this.value = '';
    this.disabled = false;
  }
  append(...children) {
    for (const child of children) {
      if (child.parentElement) child.parentElement.children = child.parentElement.children.filter(item => item !== child);
      child.parentElement = this;
      this.children.push(child);
    }
  }
  replaceChildren(...children) {
    for (const child of this.children) child.parentElement = null;
    this.children = [];
    this.append(...children);
  }
  closest(tag) { return this.tagName === tag ? this : this.parentElement?.closest(tag); }
  querySelector(selector) {
    const matches = child => selector.startsWith('.') ? child.className.split(' ').includes(selector.slice(1)) : child.tagName === selector;
    for (const child of this.children) {
      if (matches(child)) return child;
      const nested = child.querySelector(selector);
      if (nested) return nested;
    }
    return null;
  }
  after(sibling) {
    const index = this.parentElement.children.indexOf(this);
    sibling.parentElement = this.parentElement;
    this.parentElement.children.splice(index + 1, 0, sibling);
  }
}

function fixture(search, response = {
  department:{code:'assembly-technician',name:'Assembly technician'},
  positions:{'assembly-technician':'Assembly technician'},
  position:'assembly-technician',
}) {
  const el = (tag, className, text) => new Element(tag,className,text);
  const form = el('form');
  const field = el('label','field');
  const select = el('select','input');
  const submit = el('button');
  field.append(el('span','field-label','Functie / afdeling'),select,el('span','field-help','Kies een afdeling'));
  form.append(field,submit);
  form.elements = {position:select};
  form.querySelector = selector => selector === 'button[type=submit]' ? submit : null;
  const requests = [];
  const choices = [];
  const Portal = {api:async (path,options) => {
    requests.push({path,options});
    return typeof response === 'function' ? response() : response;
  }};
  const configure = () => configureApplicationDepartment({Portal,form,search,el,populateChoices:(...args) => choices.push(args)});
  return {form,field,select,submit,requests,choices,configure};
}

test('a general company link retains the ordinary department choice',async () => {
  const current = fixture('?company=scabro');
  const binding = await current.configure();
  assert.equal(current.requests.length,0);
  assert.deepEqual(current.choices,[[current.select,'positions']]);
  const body = new FormData(); body.set('position','bodyshop-coating-technician');
  assert.equal(binding.prepare(body),body);
  assert.equal(body.get('position'),'bodyshop-coating-technician');
  assert.deepEqual(binding.params,{});
});

test('a department link displays a read-only department and submits its fixed position',async () => {
  const current = fixture('?company=scabro&department=assembly-technician');
  const binding = await current.configure();
  assert.deepEqual(current.requests,[{path:'/api/application-context',options:{params:{department:'assembly-technician'}}}]);
  assert.equal(current.choices.length,0);
  const department = current.field.querySelector('input');
  assert.equal(department.readOnly,true);
  assert.equal(department.value,'Assembly technician');
  assert.equal(current.field.querySelector('select'),null);
  assert.equal(current.submit.disabled,false);
  // Changing an old field or supplying another FormData value cannot change the
  // department chosen by the external link.
  current.select.value = 'bodyshop-coating-technician';
  const body = new FormData(); body.append('position','bodyshop-coating-technician'); body.append('position','open-application');
  assert.equal(binding.prepare(body),body);
  assert.deepEqual(body.getAll('position'),['assembly-technician']);
  assert.deepEqual(binding.params,{department:'assembly-technician'});
});

test('a department form cannot be submitted while its link is being checked',async () => {
  let resolve;
  const waiting = new Promise(done => { resolve = done; });
  const current = fixture('?department=assembly-technician',() => waiting);
  const configured = current.configure();
  assert.equal(current.submit.disabled,true);
  assert.equal(current.select.disabled,true);
  resolve({department:{code:'assembly-technician',name:'Assembly technician'},positions:{'assembly-technician':'Assembly technician'}});
  await configured;
  assert.equal(current.submit.disabled,false);
});

test('internship type can change within open/intern while a different department is rejected',async () => {
  const current = fixture('?department=open%2Fintern',{
    department:{code:'open/intern',name:'Open sollicitatie / stage'},
    positions:{'mbo-hbo-internship':'Stage','open-application':'Open sollicitatie'},
    position:'open-application',
  });
  const binding = await current.configure();
  assert.equal(current.field.querySelector('input').readOnly,true);
  assert.equal(current.select.value,'open-application');
  assert.equal(current.select.disabled,false);
  assert.deepEqual(current.select.children.map(option => option.value),['mbo-hbo-internship','open-application']);
  current.select.value = 'mbo-hbo-internship';
  const body = new FormData();
  binding.prepare(body);
  assert.equal(body.get('position'),'mbo-hbo-internship');
  assert.deepEqual(binding.params,{department:'open/intern'});
  current.select.value = 'assembly-technician';
  assert.throws(() => binding.prepare(body),/gekozen afdeling/);
});

test('closed or unknown department links remain blocked instead of falling back to free choice',async () => {
  for (const reason of ['Deze afdeling is gesloten.','Deze afdeling bestaat niet.']) {
    const current = fixture('?department=assembly-technician',() => { throw new Error(reason); });
    await assert.rejects(current.configure(),new RegExp(reason.replace('.','\\.')));
    assert.equal(current.submit.disabled,true);
    assert.equal(current.select.disabled,true);
    assert.equal(current.choices.length,0);
    assert.equal(current.field.querySelector('input'),null);
  }
});

test('ambiguous links and a context from another department cannot unlock the form',async () => {
  const duplicate = fixture('?department=assembly-technician&department=open%2Fintern');
  await assert.rejects(duplicate.configure(),/geen geldige afdeling/);
  assert.equal(duplicate.requests.length,0);
  assert.equal(duplicate.submit.disabled,true);
  for (const response of [
    {department:{code:'open/intern',name:'Open'},positions:{'open-application':'Open'}},
    {department:{code:'assembly-technician',name:'Assembly technician'},positions:{}},
  ]) {
    const current = fixture('?department=assembly-technician',response);
    await assert.rejects(current.configure(),/niet beschikbaar/);
    assert.equal(current.submit.disabled,true);
    assert.equal(current.choices.length,0);
  }
});
