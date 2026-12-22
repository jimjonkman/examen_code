export default function makeFeatures(h) {
  const {Portal,$,el,put,icon,shell,requireRole,message,busy,empty,statusBadge,dateText,timeText,parseDate,initials,choiceLabel,populateChoices,confirmDialog,todayValue,localDate,removeAccountDialog,employeeHoursEditor,adminPage} = h;
  const isAdmin = () => Portal.session.user.role === 'admin';
  const companyId = () => Number(new URLSearchParams(location.search).get('company_id')) || Number(Portal.companyInfo.id);
  const scope = () => isAdmin() ? {company_id:companyId()} : {};
  const detailLink = id => Portal.link(isAdmin() ? 'admin.html' : 'employee.html',{...(isAdmin() ? {view:'applications',company_id:companyId()} : {}),id});
  const listLink = () => Portal.link(isAdmin() ? 'admin.html' : 'employee.html',isAdmin() ? {view:'applications',company_id:companyId()} : {});
  let generation = 0;

  async function loadDepartmentChoices(id = null) {
    const data = await Portal.api(id ? '/api/admin/departments' : '/api/departments',{params:id ? {company_id:id} : {}});
    Portal.departmentRows = data.departments || [];
    Portal.session.departments = Object.fromEntries(Portal.departmentRows.map(row => [row.code,row.name]));
    Portal.session.positions = data.positions || Object.fromEntries(Portal.departmentRows.filter(row => Number(row.is_active)).map(row => [row.code,row.name]));
    return data;
  }

  async function companySelector(container, onChange) {
    const {companies = []} = await Portal.api('/api/admin/companies');
    const field = el('label','field company-filter'); field.append(el('span','field-label','Bedrijf'));
    const select = el('select','input');
    for (const company of companies) { const option = el('option','',company.name); option.value = company.id; select.append(option); }
    select.value = String(companyId()); field.append(select); container.prepend(field);
    select.addEventListener('change',() => { const url = new URL(location.href); url.searchParams.set('company_id',select.value); url.searchParams.delete('id'); history.replaceState(null,'',url.pathname + url.search); onChange(); });
  }

  async function employeePage() {
    if (!requireRole(['employee','admin'])) return;
    const params = new URLSearchParams(location.search);
    if (params.get('view') === 'appointments') return employeeAppointments();
    if (/^[1-9]\d*$/.test(params.get('id') || '')) return applicationDetail(params.get('id'));
    const token = ++generation;
    shell('Sollicitaties','Bekijk de sollicitaties en de voortgang van het sollicitatieproces.',`<section class="card"><div class="panel-header"><h2>${isAdmin() ? 'Alle afdelingen' : 'Jouw afdeling'}</h2></div><div class="toolbar" id="application-toolbar"><label class="field"><span class="field-label">Status</span><select class="input" id="application-filter"><option value="all">Alle statussen</option><option value="pending">Te beoordelen</option><option value="approved">Goedgekeurd</option><option value="rejected">Afgewezen</option></select></label><label class="field"><span class="field-label">Zoeken</span><input id="application-search" class="input" placeholder="Naam, e-mail of afdeling"></label></div><div id="applications-container" class="panel-padding">Sollicitaties laden…</div><div class="table-footer" id="application-total"></div></section>`,isAdmin() ? 'applications' : 'employee');
    try {
      if (isAdmin()) { await companySelector($('#application-toolbar'),employeePage); await loadDepartmentChoices(companyId()); }
      const {applications = []} = await Portal.api('/api/applications',{params:{status:'all',...scope()}});
      if (token !== generation) return;
      function render() {
        const query = $('#application-search').value.toLocaleLowerCase('nl'); const filter = $('#application-filter').value;
        const rows = applications.filter(row => (filter === 'all' || row.status === filter) && [row.name,row.email,choiceLabel('departments',row.department)].join(' ').toLocaleLowerCase('nl').includes(query));
        put('#application-total',rows.length + ' sollicitatie(s)');
        const container = $('#applications-container');
        if (!rows.length) { empty(container,'Geen sollicitaties gevonden',!isAdmin() && !Portal.session.user.department ? 'Kies je afdeling bij Account-instellingen via je naam linksonder.' : 'Pas de filters aan of kom later terug.'); return; }
        container.innerHTML = '<div class="table-wrap"><table><thead><tr><th>Sollicitant</th><th>Afdeling</th><th>Ontvangen</th><th>Status</th><th></th></tr></thead><tbody></tbody></table></div>';
        for (const application of rows) {
          const row = el('tr'); const person = el('td'); person.append(el('strong','',application.name),el('div','small muted',application.email));
          const state = el('td'); state.append(statusBadge(application.status)); const action = el('td'); const link = el('a','text-btn','Bekijken →'); link.href = detailLink(application.id); action.append(link);
          row.append(person,el('td','',choiceLabel('departments',application.department)),el('td','',dateText(application.created_at)),state,action); $('tbody',container).append(row);
        }
      }
      $('#application-search').addEventListener('input',render); $('#application-filter').addEventListener('change',render); render();
    } catch (error) { if (token === generation) message('#page-message',error.message); }
  }

  async function applicationDetail(id) {
    if (!requireRole(['employee','admin'])) return;
    const token = ++generation;
    shell('Sollicitatiedossier','Documenten, beoordeling en interne notities.','<div id="application-detail">Dossier laden…</div>',isAdmin() ? 'applications' : 'employee');
    try {
      const {application} = await Portal.api('/api/applications/' + id,{params:scope()}); if (token !== generation) return;
      const container = $('#application-detail'); container.innerHTML = `<a class="back-link" href="${listLink()}">${icon('back')} Terug naar sollicitaties</a><div class="detail-grid"><section class="card detail-card"><h2 id="applicant-name"></h2><p id="applicant-email"></p><div id="application-status"></div><dl><div class="detail-item"><dt>Afdeling</dt><dd id="application-department"></dd></div><div class="detail-item"><dt>Ontvangen</dt><dd id="received-at"></dd></div></dl><h3>Documenten</h3><p class="small muted">PDF-bestanden kun je in een nieuw tabblad bekijken.</p><div id="application-documents"></div><h3>Interne notities</h3><p class="small muted">Alleen zichtbaar voor bevoegde medewerkers en beheerders.</p><div id="notes-list"></div><form id="note-form"><label class="field"><span class="field-label">Notitie toevoegen</span><textarea class="input" name="body" rows="4" maxlength="5000" required></textarea></label><button class="btn btn-secondary" type="submit">Notitie opslaan</button><div class="message" hidden></div></form></section><aside class="card detail-card"><h3>Beoordeling</h3><div id="review-actions"></div><div id="review-meta"></div><hr class="section-divider"><h3>Dossier verwijderen</h3><p class="small muted">Account, documenten, notities en afspraken worden verwijderd. Alleen naam en e-mailadres blijven zes maanden bewaard om opnieuw solliciteren binnen die termijn te blokkeren.</p><button class="btn btn-danger" id="delete-applicant">Sollicitant verwijderen</button></aside></div>`;
      put('#applicant-name',application.name); put('#applicant-email',application.email); put('#application-department',choiceLabel('departments',application.department)); put('#received-at',dateText(application.created_at)); $('#application-status').append(statusBadge(application.status));
      for (const [type,label] of [['cv','Curriculum vitae'],['letter','Motivatiebrief']]) {
        const doc = el('div','document-actions'); const copy = el('div'); copy.append(el('strong','',label),el('small','muted',application[type + '_name'])); doc.append(copy);
        if (/\.pdf$/i.test(application[type + '_name'] || '')) { const open = el('a','btn btn-secondary btn-small','PDF openen'); open.href = Portal.url('/api/documents/' + id,{type,disposition:'inline',...scope()}); open.target = '_blank'; open.rel = 'noopener noreferrer'; doc.append(open); }
        const download = el('a','text-btn','Downloaden'); download.href = Portal.url('/api/documents/' + id,{type,...scope()}); doc.append(download); $('#application-documents').append(doc);
      }
      if (application.status === 'pending' && !isAdmin()) {
        for (const [status,label] of [['approved','Goedkeuren en uitnodigen'],['rejected','Afwijzen']]) {
          const button = el('button',status === 'rejected' ? 'btn btn-danger' : 'btn',label); button.disabled = !application.email_verified_at;
          button.addEventListener('click',() => confirmDialog(label + '?','De sollicitant ontvangt automatisch een e-mail.',label,async () => { await Portal.api('/api/applications/' + id,{method:'PATCH',body:{status}}); await applicationDetail(id); message('#page-message','De beoordeling is opgeslagen en de e-mail staat klaar.','success'); },status === 'rejected')); $('#review-actions').append(button);
        }
        if (!application.email_verified_at) $('#review-actions').append(el('p','small muted','Beoordelen kan zodra het e-mailadres is bevestigd.'));
      } else put('#review-meta',application.reviewer_name ? 'Beoordeeld door ' + application.reviewer_name : isAdmin() ? 'De medewerker van de afdeling beoordeelt deze sollicitatie.' : 'De beoordeling is opgeslagen.');
      $('#delete-applicant').addEventListener('click',() => confirmDialog('Sollicitant definitief verwijderen?','Het hele dossier wordt verwijderd. Naam en e-mailadres worden nog zes maanden bewaard.','Definitief verwijderen',async () => { await Portal.api('/api/applications/' + id,{method:'DELETE',body:scope(),params:scope()}); location.href = listLink(); },true));
      async function loadNotes() {
        const {notes = []} = await Portal.api('/api/applications/' + id + '/notes',{params:scope()}); if (!$('#notes-list')) return;
        $('#notes-list').replaceChildren(); for (const note of notes) { const entry = el('article','internal-note'); entry.append(el('p','preserve-lines',note.body),el('small','muted',(note.author_name || 'Medewerker') + ' · ' + dateText(note.created_at,{hour:'2-digit',minute:'2-digit'}))); $('#notes-list').append(entry); }
        if (!notes.length) $('#notes-list').append(el('p','small muted','Er zijn nog geen notities.'));
      }
      $('#note-form').addEventListener('submit',async event => { event.preventDefault(); const form = event.currentTarget; const button = $('button',form); busy(button,true); try { await Portal.api('/api/applications/' + id + '/notes',{method:'POST',params:scope(),body:{body:form.elements.body.value,...scope()}}); form.reset(); await loadNotes(); message($('.message',form),'De notitie is opgeslagen.','success'); } catch (error) { message($('.message',form),error.message); } finally { busy(button,false); } });
      await loadNotes();
    } catch (error) { if (token === generation) message('#page-message',error.message); }
  }

  async function employeeAppointments() {
    if (!requireRole(['employee','admin'])) return;
    const token = ++generation;
    shell(isAdmin() ? 'Alle gesprekken' : 'Mijn gesprekken','Bekijk afspraken, berichten en de volgende stap na het gesprek.','<section class="card"><div class="panel-header" id="appointments-header"><h2>Gesprekken</h2></div><div id="employee-appointments" class="appointment-list panel-padding">Gesprekken laden…</div></section>',isAdmin() ? 'appointments' : 'appointments');
    try {
      if (isAdmin()) { await companySelector($('#appointments-header'),employeeAppointments); await loadDepartmentChoices(companyId()); }
      const {appointments = []} = await Portal.api('/api/appointments',{params:scope()}); if (token !== generation) return;
      const container = $('#employee-appointments'); container.replaceChildren();
      if (!appointments.length) { empty(container,'Nog geen gesprekken','Geplande gesprekken verschijnen hier.','calendar'); return; }
      for (const appointment of appointments) {
        const card = el('article','appointment-entry'); const header = el('div','appointment-entry-heading'); const title = el('div'); const link = el('a','',appointment.applicant_name || appointment.name || 'Sollicitant'); link.href = detailLink(appointment.application_id); title.append(link,el('p','small muted',(Number(appointment.round) === 2 ? 'Tweede gesprek' : 'Eerste gesprek') + ' · ' + choiceLabel('departments',appointment.department)));
        header.append(title,statusBadge(appointment.status)); card.append(header,el('p','',dateText(appointment.starts_at,{weekday:'long',month:'long'}) + ' · ' + timeText(appointment.starts_at) + ' – ' + timeText(appointment.ends_at)));
        if (isAdmin()) card.append(el('p','small muted','Medewerker: ' + (appointment.employee_name || 'Onbekend')));
        if (appointment.applicant_message) { const note = el('div','applicant-message'); note.append(el('strong','','Bericht van sollicitant'),el('p','preserve-lines',appointment.applicant_message)); card.append(note); }
        const actions = el('div','hours-actions'); card.append(actions);
        if (!isAdmin() && appointment.status === 'scheduled') {
          if (parseDate(appointment.ends_at).getTime() <= Date.now()) {
            for (const [outcome,label] of [['approved','Gesprek positief afronden'],['rejected','Afwijzen na gesprek']]) { const button = el('button',outcome === 'rejected' ? 'btn btn-danger btn-small' : 'btn btn-small',label); button.addEventListener('click',() => confirmDialog(label + '?',outcome === 'approved' ? 'Na een positief eerste gesprek kun je een tweede gesprek inplannen.' : 'De sollicitatie wordt afgewezen en de sollicitant ontvangt een e-mail. Een tweede gesprek is daarna niet mogelijk.',label,async () => { await Portal.api('/api/appointments/' + appointment.id + '/outcome',{method:'PATCH',body:{outcome}}); await employeeAppointments(); },outcome === 'rejected')); actions.append(button); }
          } else {
            const cancel = el('button','text-btn','Gesprek annuleren'); cancel.addEventListener('click',() => confirmDialog('Gesprek annuleren?','De sollicitant ontvangt automatisch een e-mail.','Annuleren',async () => { await Portal.api('/api/appointments/' + appointment.id,{method:'DELETE'}); await employeeAppointments(); },true)); actions.append(cancel);
          }
        }
        if (appointment.status === 'completed') {
          card.append(el('p','small',appointment.outcome === 'approved' ? 'Positief afgerond' : 'Afgewezen na gesprek'));
          const hasSecond = appointments.some(other => Number(other.application_id) === Number(appointment.application_id) && Number(other.round) === 2 && other.status !== 'cancelled');
          if (!isAdmin() && Number(appointment.round) === 1 && appointment.outcome === 'approved' && appointment.application_status !== 'rejected' && !hasSecond) { const next = el('button','btn btn-small','Tweede gesprek inplannen'); next.addEventListener('click',() => secondInterviewDialog(appointment)); actions.append(next); }
        }
        container.append(card);
      }
    } catch (error) { if (token === generation) message('#page-message',error.message); }
  }

  function secondInterviewDialog(appointment) {
    const overlay = el('div','modal-backdrop'); overlay.innerHTML = '<section class="modal" role="dialog" aria-modal="true" aria-labelledby="second-title"><h2 id="second-title">Tweede gesprek inplannen</h2><form><label class="field"><span class="field-label">Datum</span><input class="input" type="date" name="date" required></label><label class="field"><span class="field-label">Beschikbaar tijdstip</span><select class="input" name="starts_at" required><option value="">Kies eerst een datum</option></select></label><p class="small muted">De datum en tijd worden automatisch in de e-mail en agenda-uitnodiging gezet.</p><div class="message" hidden></div><div class="modal-actions"><button class="btn btn-secondary" type="button" data-close>Sluiten</button><button class="btn" type="submit">Tweede gesprek vastleggen</button></div></form></section>';
    const form = $('form',overlay); form.elements.date.min = todayValue(); form.elements.date.value = todayValue(); const close = () => overlay.remove(); $('[data-close]',overlay).addEventListener('click',close); overlay.addEventListener('keydown',event => { if (event.key === 'Escape') close(); });
    async function slots() { const selected = form.elements.date.value; form.elements.starts_at.replaceChildren(); try { const data = await Portal.api('/api/slots',{params:{date:selected,application_id:appointment.application_id}}); for (const slot of data.slots || []) if (slot.available) { const option = el('option','',timeText(slot.starts_at) + ' – ' + timeText(slot.ends_at)); option.value = slot.starts_at; form.elements.starts_at.append(option); } if (!form.elements.starts_at.options.length) { const option = el('option','','Geen beschikbare momenten'); option.value = ''; form.elements.starts_at.append(option); } } catch (error) { message($('.message',form),error.message); } }
    form.elements.date.addEventListener('change',slots); form.addEventListener('submit',async event => { event.preventDefault(); const button = $('button[type=submit]',form); busy(button,true); try { await Portal.api('/api/appointments',{method:'POST',body:{application_id:appointment.application_id,starts_at:form.elements.starts_at.value}}); close(); await employeeAppointments(); message('#page-message','Het tweede gesprek is gepland en de uitnodiging staat klaar.','success'); } catch (error) { message($('.message',form),error.message); busy(button,false); } }); document.body.append(overlay); form.elements.date.focus(); slots();
  }

  async function accountPage() {
    if (!requireRole(['employee','admin'])) return;
    const user = Portal.session.user;
    shell('Account-instellingen','Beheer je wachtwoord, afdeling en beschikbaarheid.',`<div class="account-grid"><section class="card detail-card"><h2>Wachtwoord wijzigen</h2><form id="password-form"><label class="field"><span class="field-label">Huidig wachtwoord</span><input class="input" type="password" name="current_password" autocomplete="current-password" required></label><label class="field"><span class="field-label">Nieuw wachtwoord</span><input class="input" type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required><span class="field-help">Minimaal 12 tekens.</span></label><label class="field"><span class="field-label">Herhaal nieuw wachtwoord</span><input class="input" type="password" name="confirmation" autocomplete="new-password" minlength="12" maxlength="72" required></label><button class="btn" type="submit">Wachtwoord opslaan</button><div class="message" hidden></div></form></section>${user.role === 'employee' ? '<section class="card detail-card"><h2>Mijn afdeling</h2><p class="small muted">Je ziet de sollicitaties van deze afdeling. Bestaande gesprekken blijven bij jou staan.</p><form id="department-form"><label class="field"><span class="field-label">Afdeling</span><select class="input" name="department" required></select></label><button class="btn btn-secondary" type="submit">Afdeling opslaan</button><div class="message" hidden></div></form><hr class="section-divider"><div id="own-working-hours"></div></section>' : ''}</div>`,'account');
    const form = $('#password-form'); form.addEventListener('submit',async event => { event.preventDefault(); const button = $('button',form); if (form.elements.password.value !== form.elements.confirmation.value) { message($('.message',form),'De nieuwe wachtwoorden komen niet overeen.'); return; } busy(button,true); try { const result = await Portal.api('/api/account/password',{method:'PATCH',body:{current_password:form.elements.current_password.value,password:form.elements.password.value}}); if (result.csrf_token) Portal.session.csrf_token = result.csrf_token; form.reset(); message($('.message',form),'Je wachtwoord is gewijzigd.','success'); } catch (error) { message($('.message',form),error.message); } finally { busy(button,false); } });
    if (user.role === 'employee') {
      const department = $('#department-form'); populateChoices(department.elements.department,'departments',user.department); department.addEventListener('submit',async event => { event.preventDefault(); const button = $('button',department); busy(button,true); try { const result = await Portal.api('/api/account/department',{method:'PATCH',body:{department:department.elements.department.value}}); Portal.session.user = result.user || {...user,department:department.elements.department.value}; message($('.message',department),'Je afdeling is opgeslagen.','success'); } catch (error) { message($('.message',department),error.message); } finally { busy(button,false); } });
      try { const data = await Portal.api('/api/account/working-hours'); const editor = employeeHoursEditor({...user,working_hours:data.working_hours || []},null); editor.open = true; $('#own-working-hours').append(editor); } catch (error) { message('#page-message',error.message); }
    }
  }

  async function schedulePage() {
    if (!requireRole(['applicant'])) return;
    const token = ++generation;
    shell('Mijn gesprekken','Kies een beschikbaar moment voor je eerste gesprek en volg de voortgang.',`<div class="schedule-grid"><section class="card calendar-card"><div class="panel-header"><h2 id="calendar-month"></h2><div class="calendar-controls"><button class="btn btn-secondary btn-small" id="previous-month" aria-label="Vorige maand">${icon('back')}</button><button class="btn btn-secondary btn-small" id="next-month" aria-label="Volgende maand">${icon('arrow')}</button></div></div><p class="small muted">Gekleurde bolletjes zijn dagen met beschikbare momenten. Grijze dagen zijn niet beschikbaar.</p><div class="calendar-weekdays"><span>Ma</span><span>Di</span><span>Wo</span><span>Do</span><span>Vr</span><span>Za</span><span>Zo</span></div><div class="calendar-days" id="calendar-days"></div><div class="slots-section"><strong id="slot-date"></strong><div id="slots-container">Beschikbaarheid laden…</div></div></section><aside><section class="card appointment-card"><h2>Gesprek vastleggen</h2><p id="reviewer-name" class="small muted"></p><p id="booking-summary">Kies een datum en tijdstip.</p><label class="field" id="appointment-message-field"><span class="field-label">Bericht voor je contactpersoon (optioneel)</span><textarea class="input" id="applicant-message" maxlength="2000" rows="4" placeholder="Bijvoorbeeld: ik kom met een rolstoel of heb hulp nodig met vervoer."></textarea><span class="field-help">Dit bericht verschijnt duidelijk bij je afspraak.</span></label><button class="btn btn-block" id="book-button" disabled>Gesprek bevestigen</button><div id="booking-message" class="message" hidden></div></section></aside></div><section class="card detail-card extra-section"><h2>Mijn afspraken en feedback</h2><div id="my-appointments">Afspraken laden…</div></section><section class="card detail-card extra-section"><h2>Status van mijn sollicitatie</h2><div id="application-progress"></div></section><div class="dashboard-note"><span>${icon('shield')} Je contactpersoon en bevoegde beheerders kunnen je afspraak bekijken.</span><button class="text-btn" id="remove-account">Mijn gegevens verwijderen</button></div>`,'schedule');
    let selectedDate = todayValue(); let month = new Date(selectedDate + 'T12:00:00'); let slot = null; let booked = null; let bookingAllowed = true; let availability = new Map(); let monthRequest = 0; let slotRequest = 0;
    const horizon = new Date(selectedDate + 'T12:00:00'); horizon.setDate(horizon.getDate()+90); const lastDate = localDate(horizon);
    function renderCalendar() {
      put('#calendar-month',new Intl.DateTimeFormat('nl-NL',{month:'long',year:'numeric'}).format(month)); const container = $('#calendar-days'); container.replaceChildren(); const first = new Date(month.getFullYear(),month.getMonth(),1,12); const count = new Date(month.getFullYear(),month.getMonth()+1,0).getDate(); const offset = (first.getDay()+6)%7;
      for (let i=0;i<offset;i++) container.append(el('span','calendar-day blank',''));
      for (let day=1;day<=count;day++) { const value = localDate(new Date(month.getFullYear(),month.getMonth(),day,12)); const available = availability.get(value) === true; const button = el('button','calendar-day' + (available ? ' has-availability' : ' unavailable') + (value === selectedDate ? ' selected' : ''),day); button.type = 'button'; button.disabled = value < todayValue() || value > lastDate || (!available && availability.has(value)); button.setAttribute('aria-label',dateText(value + 'T12:00:00Z',{weekday:'long',month:'long'}) + (available ? ', beschikbaar' : ', niet beschikbaar')); button.setAttribute('aria-pressed',String(value === selectedDate)); button.addEventListener('click',() => { selectedDate = value; renderCalendar(); loadSlots(); }); container.append(button); }
      $('#previous-month').disabled = month.getFullYear() === new Date(todayValue()).getFullYear() && month.getMonth() === new Date(todayValue()).getMonth(); $('#next-month').disabled = month.getFullYear() === horizon.getFullYear() && month.getMonth() === horizon.getMonth();
    }
    async function loadAvailability() { const request = ++monthRequest; try { const value = localDate(month).slice(0,7); const data = await Portal.api('/api/availability',{params:{month:value}}); if (request !== monthRequest || token !== generation) return; availability = new Map((data.days || []).map(day => [day.date,Boolean(day.available)])); renderCalendar(); } catch (error) { if (token === generation) message('#page-message',error.message); } }
    function renderSelection() { put('#booking-summary',booked ? 'Je ' + (Number(booked.round) === 2 ? 'tweede' : 'eerste') + ' gesprek staat gepland op ' + dateText(booked.starts_at) + ' om ' + timeText(booked.starts_at) + '.' : slot ? dateText(slot.starts_at) + ' · ' + timeText(slot.starts_at) + ' – ' + timeText(slot.ends_at) : bookingAllowed ? 'Kies een datum en beschikbaar tijdstip.' : 'Een volgend gesprek wordt door je contactpersoon ingepland.'); $('#book-button').disabled = !slot || !!booked || !bookingAllowed; $('#appointment-message-field').hidden = !!booked || !bookingAllowed; }
    async function loadSlots() { const request = ++slotRequest; slot = null; renderSelection(); put('#slot-date',dateText(selectedDate + 'T12:00:00Z',{weekday:'long',month:'long'})); $('#slots-container').textContent = 'Tijdstippen laden…'; try { const data = await Portal.api('/api/slots',{params:{date:selectedDate}}); if (request !== slotRequest || token !== generation) return; booked = data.appointment?.status === 'scheduled' ? data.appointment : null; bookingAllowed = data.booking_allowed !== false; put('#reviewer-name','Je contactpersoon: ' + (data.employee?.name || 'Medewerker')); const container = $('#slots-container'); container.replaceChildren(); const grid = el('div','slots-grid'); for (const item of data.slots || []) { const button = el('button','slot-btn',timeText(item.starts_at)); button.disabled = !item.available || !!booked || !bookingAllowed; button.type = 'button'; button.addEventListener('click',() => { slot = item; grid.querySelectorAll('button').forEach(node => node.classList.toggle('selected',node === button)); renderSelection(); }); grid.append(button); } if (!grid.children.length) empty(container,'Geen beschikbare momenten','Kies een dag met een gekleurd bolletje.','calendar'); else container.append(grid); renderSelection(); } catch (error) { if (token === generation) { message('#booking-message',error.message); $('#slots-container').textContent = ''; } } }
    async function loadAppointments() {
      const {appointments = []} = await Portal.api('/api/appointments'); if (token !== generation) return; const container = $('#my-appointments'); container.replaceChildren();
      for (const appointment of appointments) { const entry = el('article','appointment-entry'); entry.append(el('h3','',Number(appointment.round) === 2 ? 'Tweede gesprek' : 'Eerste gesprek'),el('p','',dateText(appointment.starts_at,{weekday:'long',month:'long'}) + ' · ' + timeText(appointment.starts_at)),statusBadge(appointment.status));
        if (appointment.applicant_message) entry.append(el('p','preserve-lines',appointment.applicant_message));
        if (appointment.status === 'scheduled' && parseDate(appointment.starts_at).getTime() > Date.now()) { const cancel = el('button','text-btn','Gesprek annuleren'); cancel.addEventListener('click',() => confirmDialog('Gesprek annuleren?','Je contactpersoon ontvangt automatisch een bericht.' + (Number(appointment.round) === 2 ? ' Neem contact op voor een nieuw tweede gesprek.' : ' Je kunt daarna opnieuw een eerste gesprek plannen.'),'Annuleren',async () => { await Portal.api('/api/appointments/' + appointment.id,{method:'DELETE'}); await schedulePage(); },true)); entry.append(cancel); }
        if (appointment.status !== 'cancelled' && parseDate(appointment.ends_at).getTime() <= Date.now()) { if (appointment.feedback_submitted || appointment.has_feedback || appointment.feedback) entry.append(el('p','small muted','Bedankt, je feedback is ontvangen.')); else { const feedback = el('button','btn btn-secondary btn-small','Geef feedback over dit gesprek'); feedback.addEventListener('click',() => feedbackDialog(appointment,feedback)); entry.append(feedback); } }
        container.append(entry);
      }
      if (!appointments.length) empty(container,'Nog geen afspraak','Plan je eerste gesprek in de kalender.','calendar');
    }
    $('#previous-month').addEventListener('click',() => { month = new Date(month.getFullYear(),month.getMonth()-1,1,12); availability.clear(); renderCalendar(); loadAvailability(); }); $('#next-month').addEventListener('click',() => { month = new Date(month.getFullYear(),month.getMonth()+1,1,12); availability.clear(); renderCalendar(); loadAvailability(); });
    $('#book-button').addEventListener('click',() => { if (!slot) return; const chosen = slot; const applicantMessage = $('#applicant-message').value; confirmDialog('Gesprek bevestigen?',dateText(chosen.starts_at,{weekday:'long',month:'long'}) + ' om ' + timeText(chosen.starts_at) + '. Je ontvangt een bevestiging per e-mail.','Bevestigen',async () => { await Portal.api('/api/appointments',{method:'POST',body:{starts_at:chosen.starts_at,applicant_message:applicantMessage}}); await schedulePage(); message('#booking-message','Je gesprek staat gepland.','success'); }); }); $('#remove-account').addEventListener('click',removeAccountDialog);
    renderCalendar(); await Promise.all([loadAvailability(),loadSlots(),loadAppointments(),statusPanel($('#application-progress'))]);
  }

  async function statusPanel(container) {
    try { const {application} = await Portal.api('/api/applications/mine'); if (!container.isConnected) return; if (!application) { container.textContent = 'Er is geen sollicitatie gevonden.'; return; } container.append(statusBadge(application.status)); const info = el('p','small muted'); const button = el('button','btn btn-secondary btn-small','Vraag om een statusupdate'); button.disabled = !application.can_request_status; info.textContent = application.status === 'rejected' ? 'Je sollicitatie is afgewezen. Voor dit dossier is geen statusverzoek meer beschikbaar.' : application.can_request_status ? 'Je contactpersoon ontvangt je verzoek per e-mail.' : 'Een statusupdate aanvragen kan na twee werkdagen. ' + (application.status_request_available_at ? 'Beschikbaar vanaf ' + dateText(application.status_request_available_at,{hour:'2-digit',minute:'2-digit'}) + '.' : ''); container.append(info,button); button.addEventListener('click',async () => { busy(button,true); try { const result = await Portal.api('/api/applications/' + application.id + '/status-request',{method:'POST'}); message(container,result.message || 'Je verzoek is verstuurd. Je contactpersoon neemt contact met je op.','success'); } catch (error) { message(container,error.message); } }); } catch (error) { message(container,error.message); }
  }

  function feedbackDialog(appointment, trigger) {
    const overlay = el('div','modal-backdrop'); overlay.innerHTML = '<section class="modal" role="dialog" aria-modal="true" aria-labelledby="feedback-title"><h2 id="feedback-title">Hoe heb je het gesprek ervaren?</h2><p class="small muted">Je feedback helpt ons het sollicitatieproces te verbeteren. Alleen beheerders zien de resultaten.</p><form><div id="feedback-ratings"></div><label class="field"><span class="field-label">Wat kunnen we verbeteren? (optioneel)</span><textarea name="comment" class="input" rows="4" maxlength="3000"></textarea></label><div class="message" hidden></div><div class="modal-actions"><button class="btn btn-secondary" type="button" data-close>Sluiten</button><button class="btn" type="submit">Feedback versturen</button></div></form></section>';
    const form = $('form',overlay); for (const [name,label] of [['communication','Communicatie'],['clarity','Duidelijkheid'],['respect','Respectvolle behandeling']]) { const field = el('label','field'); const select = el('select','input'); select.name = name; select.required = true; const placeholder = el('option','','Kies een beoordeling'); placeholder.value = ''; select.append(placeholder); for (let score=1;score<=5;score++) { const option = el('option','',score + ' / 5' + (score === 1 ? ' · Kan veel beter' : score === 5 ? ' · Heel goed' : '')); option.value = score; select.append(option); } field.append(el('span','field-label',label),select); $('#feedback-ratings',overlay).append(field); }
    const close = () => { overlay.remove(); trigger.focus(); }; $('[data-close]',overlay).addEventListener('click',close); overlay.addEventListener('keydown',event => { if (event.key === 'Escape') close(); }); form.addEventListener('submit',async event => { event.preventDefault(); const button = $('button[type=submit]',form); busy(button,true); try { await Portal.api('/api/appointments/' + appointment.id + '/feedback',{method:'POST',body:{communication:Number(form.elements.communication.value),clarity:Number(form.elements.clarity.value),respect:Number(form.elements.respect.value),comment:form.elements.comment.value}}); close(); trigger.replaceWith(el('p','small muted','Bedankt, je feedback is ontvangen.')); } catch (error) { message($('.message',form),error.message); busy(button,false); } }); document.body.append(overlay); $('select',overlay).focus();
  }

  async function dashboardPage() { if (!requireRole(['applicant'])) return; shell('Mijn sollicitatie','Volg je sollicitatie en houd contact met je contactpersoon.','<section class="card detail-card"><h2 id="welcome-name"></h2><p>Bekijk je gesprekken, geef feedback of vraag om een statusupdate.</p><a class="btn" href="' + Portal.link('schedule.html') + '">Naar mijn gesprekken →</a><hr class="section-divider"><div id="dashboard-status"></div></section>','dashboard'); put('#welcome-name','Welkom, ' + Portal.session.user.name); await statusPanel($('#dashboard-status')); }

  async function adminOverview() {
    const view = new URLSearchParams(location.search).get('view');
    if (view === 'applications') return employeePage(); if (view === 'appointments') return employeeAppointments();
    if (view !== 'feedback') return false;
    const token = ++generation; shell('Feedback op gesprekken','Inzicht in de ervaring van sollicitanten, per medewerker en voor het hele bedrijf.','<section class="card detail-card"><div class="panel-header" id="feedback-header"><h2>Ervaring van sollicitanten</h2></div><div id="feedback-overview">Feedback laden…</div></section>','feedback');
    try { await companySelector($('#feedback-header'),adminOverview); const data = await Portal.api('/api/admin/feedback',{params:scope()}); if (token !== generation) return; const container = $('#feedback-overview'); container.replaceChildren(); container.append(el('p','small muted',(data.summary?.responses || 0) + ' ontvangen beoordeling(en). Scores lopen van 1 tot 5.'));
      function chart(title,values) { const block = el('section','feedback-chart'); block.append(el('h3','',title)); for (const [key,label] of [['communication','Communicatie'],['clarity','Duidelijkheid'],['respect','Respect']]) { const row = el('div','feedback-bar-row'); const track = el('div','feedback-bar-track'); const fill = el('span','feedback-bar-fill'); const value = Number(values[key] || 0); fill.style.width = (value/5*100) + '%'; track.append(fill); track.setAttribute('role','meter'); track.setAttribute('aria-label',label); track.setAttribute('aria-valuemin','0'); track.setAttribute('aria-valuemax','5'); track.setAttribute('aria-valuenow',String(value)); row.append(el('span','',label),track,el('strong','',value ? value.toFixed(1) + ' / 5' : '—')); block.append(row); } return block; }
      container.append(chart('Hele bedrijf',data.summary || {})); for (const employee of data.employees || []) container.append(chart(employee.employee_name + ' · ' + employee.responses + ' beoordeling(en)',employee));
      const comments = el('div'); comments.append(el('h3','','Opmerkingen')); for (const comment of data.comments || []) { const entry = el('article','internal-note'); entry.append(el('p','preserve-lines',comment.comment),el('small','muted',comment.employee_name + ' · ' + dateText(comment.created_at))); comments.append(entry); } if (!(data.comments || []).length) comments.append(el('p','small muted','Nog geen opmerkingen ontvangen.')); container.append(comments);
    } catch (error) { if (token === generation) message('#page-message',error.message); }
    return true;
  }

  function enhanceCompanyForm(form, company) {
    const section = el('section','workspace-settings'); section.innerHTML = '<div class="form-section-label">Werkruimtekleur</div><p class="small muted">Geef elke rol een eigen achtergrondkleur in de zijbalk.</p><div class="tabs" role="tablist" aria-label="Werkruimtekleur per rol"></div><div id="workspace-color-fields"></div>';
    const entries = [['employee','Medewerker'],['admin','Beheerder'],['applicant','Goedgekeurde sollicitant']];
    for (const [index,[role,label]] of entries.entries()) { const key = 'workspace_' + role + '_color'; const tab = el('button','tab' + (!index ? ' active' : ''),label); tab.type = 'button'; tab.setAttribute('role','tab'); tab.setAttribute('aria-selected',String(index === 0)); const field = el('label','field'); field.dataset.workspaceRole = role; field.hidden = index !== 0; const input = el('input','input'); input.name = key; input.pattern = '#[0-9a-fA-F]{6}'; input.maxLength = 7; input.required = true; input.value = company?.theme?.[key] || (role === 'admin' ? '#263c3b' : role === 'employee' ? '#33546b' : '#46664b'); const picker = el('input'); picker.type = 'color'; picker.value = input.value; picker.setAttribute('aria-label',label + ' kleur kiezen'); input.addEventListener('invalid',() => tab.click()); picker.addEventListener('input',() => { input.value = picker.value; }); input.addEventListener('input',() => { if (/^#[0-9a-f]{6}$/i.test(input.value)) picker.value = input.value; }); const colors = el('span','color-field'); colors.append(picker,input); field.append(el('span','field-label',label + ' · hexkleur'),colors); $('#workspace-color-fields',section).append(field); $('.tabs',section).append(tab); tab.addEventListener('click',() => { section.querySelectorAll('[role=tab]').forEach(item => { item.classList.toggle('active',item === tab); item.setAttribute('aria-selected',String(item === tab)); }); section.querySelectorAll('[data-workspace-role]').forEach(item => item.hidden = item.dataset.workspaceRole !== role); }); }
    const calendar = el('label','field'); const color = el('input','input'); color.name = 'calendar_color'; color.pattern = '#[0-9a-fA-F]{6}'; color.maxLength = 7; color.required = true; color.value = company?.theme?.calendar_color || company?.theme?.primary_color || '#263c3b'; calendar.append(el('span','field-label','Kalender · kleur van beschikbare dagen (hex)'),color); section.append(calendar); form.elements.font_family.closest('label').before(section);
    const hidden = form.elements.mail_templates; const details = hidden.closest('details'); details.hidden = true;
    const editor = el('section','mail-template-editor'); editor.append(el('h3','','E-mailsjablonen'),el('p','field-help','Vul per bericht het onderwerp en de tekst in. Laat beide velden leeg om de standaardtekst te gebruiken. Datum en tijd worden automatisch ingevuld bij {starts_at}. Andere invulvelden: {name}, {company_name}, {employee_name}, {applicant_name}, {setup_url}, {verification_url}.'));
    const labels = [['application_approved','Goedkeuring sollicitatie'],['application_rejected','Afwijzing sollicitatie'],['appointment_second','Uitnodiging tweede gesprek'],['appointment_confirmation','Bevestiging eerste gesprek'],['appointment_cancelled','Annulering gesprek'],['application_received','Sollicitatie ontvangen'],['verify_email','E-mailadres bevestigen'],['set_password','Wachtwoord instellen / medewerker uitnodigen'],['employee_appointment_confirmation','Nieuw gesprek voor medewerker'],['employee_appointment_second','Tweede gesprek voor medewerker'],['employee_appointment_cancelled','Geannuleerd gesprek voor medewerker'],['application_status_request','Statusvraag aan medewerker']]; const fields = [];
    for (const [key,label] of labels) { const group = el('details','template-group'); const summary = el('summary','',label); const subjectField = el('label','field'); const subject = el('input','input'); subject.maxLength = 180; subject.value = company?.mail_templates?.[key]?.subject || ''; subject.placeholder = company?.mail_template_defaults?.[key]?.subject || 'Standaardonderwerp gebruiken'; subjectField.append(el('span','field-label','Onderwerp'),subject); const bodyField = el('label','field'); const body = el('textarea','input'); body.rows = 6; body.maxLength = 10000; body.value = company?.mail_templates?.[key]?.body || ''; body.placeholder = company?.mail_template_defaults?.[key]?.body || 'Standaardbericht gebruiken'; bodyField.append(el('span','field-label','Bericht'),body); subject.addEventListener('invalid',() => group.open = true); body.addEventListener('invalid',() => group.open = true); group.append(summary,subjectField,bodyField); editor.append(group); fields.push({key,subject,body}); }
    for (const {subject,body} of fields) { subject.addEventListener('input',() => subject.setCustomValidity('')); body.addEventListener('input',() => body.setCustomValidity('')); }
    details.after(editor); form.addEventListener('submit',event => { const templates = {}; let invalid = null; for (const {key,subject,body} of fields) { subject.setCustomValidity(''); body.setCustomValidity(''); if (subject.value.trim() || body.value.trim()) { subject.setCustomValidity(subject.value.trim() ? '' : 'Vul ook een onderwerp in.'); body.setCustomValidity(!body.value.trim() ? 'Vul ook een bericht in.' : new TextEncoder().encode(body.value).length > 10000 ? 'Het bericht mag maximaal 10.000 bytes bevatten.' : ''); if (!subject.validity.valid || !body.validity.valid) invalid ||= !subject.validity.valid ? subject : body; templates[key] = {subject:subject.value.trim(),body:body.value.trim()}; } } hidden.value = JSON.stringify(templates); if (invalid) { event.preventDefault(); event.stopImmediatePropagation(); invalid.closest('details').open = true; invalid.reportValidity(); } },true);
    if (company) departmentManager(company);
  }

  async function departmentManager(company) {
    const section = el('section','card admin-form-card extra-section'); section.innerHTML = '<h2>Afdelingen beheren</h2><p class="small muted">Inactieve afdelingen blijven intern beschikbaar, maar accepteren geen nieuwe sollicitaties. Een gebruikte afdeling kun je inactief maken; verwijderen kan als er geen dossiers of medewerkers meer aan gekoppeld zijn.</p><div class="department-list"></div><h3>Afdeling toevoegen</h3><form class="department-create-form"><label class="field"><span class="field-label">Naam</span><input name="name" class="input" required maxlength="100"></label><button class="btn btn-secondary" type="submit">Afdeling toevoegen</button></form><div class="message" hidden></div>';
    $('#employee-management').before(section); const target = $('.message',section);
    async function load() {
      const {departments = []} = await Portal.api('/api/admin/departments',{params:{company_id:company.id}});
      if (!section.isConnected) return;
      Portal.session.departments = Object.fromEntries(departments.map(row => [row.code,row.name]));
      document.querySelectorAll('#employee-management select[name=department]').forEach(select => { const selected = select.value; populateChoices(select,'departments',selected); });
      const container = $('.department-list',section); container.replaceChildren();
      for (const department of departments) {
        const form = el('form','department-admin-row'); const field = el('label','field'); const input = el('input','input');
        input.value = department.name; input.required = true; input.maxLength = 100; field.append(el('span','field-label','Afdelingsnaam'),input);
        const activeLabel = el('label','checkbox-label'); const active = el('input'); active.type = 'checkbox'; active.checked = Boolean(Number(department.is_active));
        activeLabel.append(active,document.createTextNode('Actief voor sollicitanten'));
        const save = el('button','btn btn-secondary btn-small','Opslaan'); save.type = 'submit';
        const remove = el('button','text-btn','Verwijderen'); remove.type = 'button';
        remove.addEventListener('click',() => confirmDialog('Afdeling verwijderen?',department.name + ' wordt verwijderd als er geen medewerkers of dossiers meer aan gekoppeld zijn.','Verwijderen',async () => { await Portal.api('/api/admin/departments/' + department.id,{method:'DELETE',params:{company_id:company.id}}); await load(); },true));
        form.append(field,activeLabel,save,remove);

        const applicationUrl = department.application_url || new URL('/apply.html?company=' + encodeURIComponent(company.slug) + '&department=' + encodeURIComponent(department.code),location.origin).href;
        const linkBlock = el('div','department-application-link'); const linkField = el('label','field'); const linkInput = el('input','input');
        linkInput.type = 'url'; linkInput.readOnly = true; linkInput.value = applicationUrl;
        linkInput.addEventListener('focus',() => linkInput.select());
        linkField.append(el('span','field-label','Sollicitatielink voor de bedrijfswebsite'),linkInput);
        const linkActions = el('div','hours-actions'); const copy = el('button','btn btn-secondary btn-small','Link kopiëren'); copy.type = 'button';
        copy.addEventListener('click',async () => {
          try { await navigator.clipboard.writeText(applicationUrl); copy.textContent = 'Gekopieerd'; }
          catch (_) { linkInput.focus(); linkInput.select(); message(target,'Selecteer en kopieer de sollicitatielink handmatig.','info'); }
        });
        const open = el('a','text-btn','Openen'); open.href = applicationUrl; open.target = '_blank'; open.rel = 'noopener noreferrer';
        linkActions.append(copy,open); linkBlock.append(linkField,linkActions,el('p','field-help',Number(department.is_active) ? 'De afdeling staat via deze link vast in het sollicitatieformulier.' : 'Deze afdeling is gesloten. De link accepteert weer sollicitaties zodra je de afdeling actief zet.'));
        form.append(linkBlock);

        form.addEventListener('submit',async event => { event.preventDefault(); busy(save,true); try { await Portal.api('/api/admin/departments/' + department.id,{method:'PATCH',body:{company_id:company.id,name:input.value,is_active:active.checked}}); await load(); message(target,'Afdeling opgeslagen.','success'); } catch (error) { message(target,error.message); } finally { busy(save,false); } });
        container.append(form);
      }
    }
    $('.department-create-form',section).addEventListener('submit',async event => { event.preventDefault(); const form = event.currentTarget; const button = $('button',form); busy(button,true); try { await Portal.api('/api/admin/departments',{method:'POST',body:{company_id:company.id,name:form.elements.name.value,is_active:true}}); form.reset(); await load(); message(target,'Afdeling toegevoegd.','success'); } catch (error) { message(target,error.message); } finally { busy(button,false); } }); try { await load(); } catch (error) { message(target,error.message); }
  }

  return {employeePage,applicationDetail,employeeAppointments,accountPage,schedulePage,dashboardPage,adminOverview,enhanceCompanyForm,loadDepartmentChoices};
}
