/* global wpffFaq, tinymce */
;(function () {
  'use strict'

  const repeater = document.getElementById('wpff-faq-repeater')
  const addBtn = document.getElementById('wpff-add-row')

  if (!repeater || !addBtn) return

  // -------------------------------------------------------------------------
  // Helpers
  // -------------------------------------------------------------------------

  function getMaxIndex() {
    let max = -1
    repeater.querySelectorAll('.wpff-qa-row').forEach(function (row) {
      const idx = parseInt(row.dataset.index, 10)
      if (!isNaN(idx) && idx > max) max = idx
    })
    return max
  }

  function initEditor(editorId) {
    if (typeof tinymce === 'undefined') return
    if (tinymce.get(editorId)) tinymce.get(editorId).remove()
    tinymce.init({
      selector: '#' + editorId,
      paste_remove_styles: true,
      paste_remove_spans: true,
      paste_strip_class_attributes: 'all',
      paste_retain_style_properties: '',
      valid_elements: 'p,br,strong,b,em,i,ul,ol,li,a[href|target],blockquote',
      plugins: 'paste,lists,link,wordpress,wplink',
      toolbar: 'bold italic bullist numlist link unlink removeformat',
      menubar: false,
      statusbar: true,
      resize: true
    })
  }

  function destroyEditor(editorId) {
    if (typeof tinymce !== 'undefined' && tinymce.get(editorId)) {
      tinymce.get(editorId).remove()
    }
  }

  // -------------------------------------------------------------------------
  // Add row via Ajax
  // -------------------------------------------------------------------------

  addBtn.addEventListener('click', function () {
    const newIndex = getMaxIndex() + 1

    addBtn.disabled = true
    addBtn.textContent = 'Adding...'

    const body = new URLSearchParams({
      action: 'wpff_faq_new_row',
      nonce: wpffFaq.nonce,
      index: newIndex
    })

    fetch(wpffFaq.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    })
      .then(function (res) {
        return res.json()
      })
      .then(function (response) {
        if (response.success && response.data.html) {
          const temp = document.createElement('div')
          temp.innerHTML = response.data.html
          while (temp.firstChild) {
            repeater.appendChild(temp.firstChild)
          }
          initEditor('wpff_qa_answer_' + newIndex)
        }
      })
      .catch(function () {
        window.alert('Could not add a new row. Please try again.')
      })
      .finally(function () {
        addBtn.disabled = false
        addBtn.textContent = '+ Add Question'
      })
  })

  // -------------------------------------------------------------------------
  // Remove row (event delegation)
  // -------------------------------------------------------------------------

  repeater.addEventListener('click', function (e) {
    const btn = e.target.closest('.wpff-remove-row')
    if (!btn) return

    if (!window.confirm(wpffFaq.confirmRemove)) return

    const row = btn.closest('.wpff-qa-row')
    const editorId = 'wpff_qa_answer_' + row.dataset.index

    destroyEditor(editorId)
    row.remove()
  })

  // -------------------------------------------------------------------------
  // Sync editors to textareas before save
  // -------------------------------------------------------------------------

  const postForm = document.getElementById('post')
  if (postForm) {
    postForm.addEventListener('submit', function () {
      if (typeof tinymce === 'undefined') return
      repeater.querySelectorAll('.wpff-qa-row').forEach(function (row) {
        const editor = tinymce.get('wpff_qa_answer_' + row.dataset.index)
        if (editor) editor.save()
      })
    })
  }
})()
