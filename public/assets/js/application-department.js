// Een bedrijfslink bepaalt de afdeling; de API controleert diezelfde afdeling bij verzenden.
export async function configureApplicationDepartment({Portal,form,search,el,populateChoices}) {
  const query = new URLSearchParams(search);
  const positionSelect = form.elements.position;
  if (!query.has('department')) {
    populateChoices(positionSelect,'positions');
    return {params:{},prepare:body => body};
  }

  const submit = form.querySelector('button[type=submit]');
  const field = positionSelect.closest('label');
  const help = field.querySelector('.field-help');
  submit.disabled = true;
  positionSelect.disabled = true;
  help.textContent = 'De afdeling van je sollicitatielink wordt gecontroleerd…';
  const unavailable = error => {
    help.textContent = 'Deze afdeling is niet beschikbaar. Gebruik een actuele sollicitatielink van de bedrijfswebsite.';
    return error;
  };
  if (query.getAll('department').length !== 1) throw unavailable(new Error('Deze sollicitatielink bevat geen geldige afdeling. Open de afdeling opnieuw via de bedrijfswebsite.'));

  const department = query.get('department');
  let context;
  try { context = await Portal.api('/api/application-context',{params:{department}}); }
  catch (error) { throw unavailable(error); }
  const entries = Object.entries(context.positions || {});
  if (!context.department || context.department.code !== department || !entries.length) {
    throw unavailable(new Error('Deze sollicitatielink is niet beschikbaar. Open de afdeling opnieuw via de bedrijfswebsite.'));
  }

  const lockedDepartment = el('input','input');
  lockedDepartment.type = 'text';
  lockedDepartment.readOnly = true;
  lockedDepartment.value = context.department.name;
  const fixedHelp = el('span','field-help','Deze afdeling is gekozen via de bedrijfswebsite en kan hier niet worden gewijzigd.');
  field.replaceChildren(el('span','field-label','Afdeling'),lockedDepartment,fixedHelp);

  const fixedPosition = entries.length === 1 ? entries[0][0] : null;
  if (fixedPosition === null) {
    const typeField = el('label','field');
    positionSelect.replaceChildren();
    for (const [value,label] of entries) {
      const option = el('option','',label);
      option.value = value;
      positionSelect.append(option);
    }
    positionSelect.value = Object.hasOwn(context.positions,context.position) ? context.position : entries[0][0];
    positionSelect.disabled = false;
    typeField.append(el('span','field-label','Sollicitatietype'),positionSelect);
    field.after(typeField);
  }

  submit.disabled = false;
  return {
    params:{department},
    prepare(body) {
      const position = fixedPosition ?? positionSelect.value;
      if (!Object.hasOwn(context.positions,position)) throw new Error('Kies een sollicitatietype binnen de gekozen afdeling.');
      body.set('position',position);
      return body;
    }
  };
}
