---
applyTo: "**/*.js"
---

# Cacti JavaScript instructions

Cacti pages ship jQuery; plugin JavaScript uses it for every DOM lookup and change.

* Use the `$` alias, never `jQuery` or `window.jQuery`.
* Select elements with jQuery: `$('#id')`, `$('.class')`, `$(el).find(...)`, not `document.getElementById()`, `document.querySelector()` or `querySelectorAll()`.
* Change the DOM with jQuery: `.attr()`, `.data()`, `.val()`, `.text()`, `.html()`, `.addClass()`, `.css()`, `.append()`, `.empty()`, `$('<tag>')`, not `setAttribute()`, `classList`, `innerHTML`, `textContent`, `style` or `createElement()`.
* Bind events with `.on()` / `.off()` and a namespace (`'click.restapi'`), and use `$(function () { ... })` for ready code; it runs again on Cacti's ajax page loads.
* Use `$.ajax()`, `$.post()` and `$.each()` rather than `fetch()` and manual loops over objects.
* Unwrap with `.get(0)` only where an API needs a DOM element (core `cards.js`, a custom element's methods), and comment the few native calls jQuery cannot replace.
