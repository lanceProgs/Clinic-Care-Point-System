document.querySelectorAll('[data-modal]').forEach(button => {
  button.addEventListener('click', () => {
    const dialog = document.getElementById(button.dataset.modal);
    if (dialog?.id === 'patient-modal') {
      dialog.querySelector('form').reset();
      dialog.querySelector('[name="id"]').value = '';
      dialog.querySelector('h2').textContent = 'Add patient';
    }
    if (dialog?.id === 'inventory-modal') {
      dialog.querySelector('form').reset();
      dialog.querySelector('[name="id"]').value = '';
      dialog.querySelector('h2').textContent = 'Add inventory item';
    }
    if (dialog?.id === 'appointment-modal') {
      dialog.querySelector('form').reset();
      refreshAppointmentPatientOptions();
    }
    dialog?.showModal();
  });
});
function toggleConfirmationFields(statusSelect) {
  const form = statusSelect.closest('.appointment-status-form');
  const fields = form?.querySelector('.confirmation-fields');
  if (!fields) return;
  const show = statusSelect.value === 'Confirmed';
  fields.hidden = !show;
  fields.querySelectorAll('[name="confirmed_date"], [name="confirmed_time"]').forEach(input => {
    input.required = show;
  });
}
function toggleAppointmentEditor(button) {
  const form = button.nextElementSibling;
  const editor = form?.querySelector('.appointment-editor');
  if (!editor) return;
  editor.hidden = !editor.hidden;
  button.hidden = !editor.hidden;
}
document.querySelectorAll('.appointment-status-form select[name="status"]').forEach(toggleConfirmationFields);
const appointmentDate = document.getElementById('appointment-date');
const appointmentPatient = document.getElementById('appointment-patient');
function refreshAppointmentPatientOptions() {
  if (!appointmentDate || !appointmentPatient) return;
  const chosenDate = appointmentDate.value;
  let selectedBecameUnavailable = false;
  [...appointmentPatient.options].forEach(option => {
    const dates = (option.dataset.bookedDates || '').split(',');
    const unavailable = Boolean(option.value && chosenDate && dates.includes(chosenDate));
    if (unavailable && option.selected) selectedBecameUnavailable = true;
    option.disabled = unavailable;
  });
  if (selectedBecameUnavailable) appointmentPatient.value = '';
}
appointmentDate?.addEventListener('change', refreshAppointmentPatientOptions);
refreshAppointmentPatientOptions();
document.querySelectorAll('[data-close]').forEach(button => {
  button.addEventListener('click', () => button.closest('dialog')?.close());
});
document.querySelectorAll('dialog').forEach(dialog => dialog.addEventListener('click', event => {
  if (event.target === dialog) dialog.close();
}));
function editPatient(patient) {
  const dialog = document.getElementById('patient-modal');
  const form = dialog.querySelector('form');
  form.querySelector('[name="id"]').value = patient.id;
  ['first_name','middle_name','last_name','suffix','age','birth_date','sex','phone','address','blood_type','allergies','emergency_contact','notes'].forEach(key => {
    const field = form.elements.namedItem(key);
    if (field) field.value = patient[key] || '';
  });
  dialog.querySelector('h2').textContent = 'Edit patient';
  dialog.showModal();
}
function viewPatient(patient) {
  const dialog = document.getElementById('patient-view-modal');
  if (!dialog) return;
  const displayDate = value => {
    if (!value) return 'Not provided';
    const parsed = new Date(`${value}T00:00:00`);
    return Number.isNaN(parsed.getTime()) ? value : parsed.toLocaleDateString(undefined, {year: 'numeric', month: 'short', day: 'numeric'});
  };
  let age = patient.age;
  if ((age === null || age === '') && patient.birth_date) {
    const birthDate = new Date(`${patient.birth_date}T00:00:00`);
    if (!Number.isNaN(birthDate.getTime())) {
      const today = new Date();
      age = today.getFullYear() - birthDate.getFullYear();
      if (today.getMonth() < birthDate.getMonth() || (today.getMonth() === birthDate.getMonth() && today.getDate() < birthDate.getDate())) age--;
    }
  }
  document.getElementById('patient-view-name').textContent = [patient.first_name, patient.middle_name, patient.last_name, patient.suffix].filter(Boolean).join(' ');
  document.getElementById('patient-view-number').textContent = patient.patient_no || '';
  const values = {...patient, age: age === null || age === '' ? 'Not provided' : `${age} years`, birth_date: displayDate(patient.birth_date), created_at: displayDate((patient.created_at || '').slice(0, 10))};
  dialog.querySelectorAll('[data-patient-field]').forEach(element => {
    const value = values[element.dataset.patientField];
    element.textContent = value === null || value === undefined || value === '' ? 'Not provided' : String(value);
  });
  dialog.showModal();
}
function adjustStock(id, name) {
  const dialog = document.getElementById('adjust-modal');
  dialog.querySelector('[name="id"]').value = id;
  dialog.querySelector('#adjust-label').textContent = `Adjust ${name}: enter a positive number for received stock, or a negative number for stock used.`;
  dialog.showModal();
}
function editInventory(item) {
  const dialog = document.getElementById('inventory-modal');
  const form = dialog.querySelector('form');
  form.reset();
  form.elements.namedItem('id').value = item.id;
  ['item_name','category','quantity','unit','reorder_level','expiry_date','supplier','public_description'].forEach(key => {
    const field = form.elements.namedItem(key);
    if (field) field.value = item[key] ?? '';
  });
  const medicineField = form.elements.namedItem('is_medicine');
  const publicVisibleField = form.elements.namedItem('public_visible');
  if (medicineField) medicineField.checked = Number(item.is_medicine) === 1;
  if (publicVisibleField) publicVisibleField.checked = Number(item.public_visible) === 1;
  dialog.querySelector('h2').textContent = 'Edit inventory item';
  dialog.showModal();
}
function editConsultationRecord(record) {
  const dialog = document.getElementById('record-edit-modal');
  if (!dialog) return;
  const form = dialog.querySelector('form');
  form.elements.namedItem('record_id').value = record.id;
  ['visit_date','physician','chief_complaint','diagnosis','treatment','prescription','allergies','blood_type','follow_up_date'].forEach(key => {
    const field = form.elements.namedItem(key);
    if (field) field.value = record[key] ?? '';
  });
  dialog.showModal();
}
document.querySelector('.history-modal')?.showModal();
