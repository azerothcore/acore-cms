/*
 * A <select> with icons next to each option. Native options can't show images, so the select is
 * hidden and driven by a select-only combobox (WAI-ARIA APG pattern). The select keeps the value,
 * stays in its form and still fires "change", so code listening to it keeps working.
 *
 * Selects with a data-icon-select attribute are enhanced on load, each option's icons taken from
 * its data-icons attribute (space separated URLs). Scripts can call
 * window.acoreIconSelect.enhance(select, iconsFor), iconsFor(option) returning the icon URLs.
 */
(function () {
  let count = 0;

  function enhance(select, iconsFor) {
    if (!select.id) {
      select.id = `acore-icon-select-${++count}`;
    }
    // getRootNode: the select may not be in the page yet
    const label =
      select.getRootNode().querySelector?.(`#${CSS.escape(select.id)}-label`) || (select.labels && select.labels[0]);
    if (label && !label.id) {
      label.id = `${select.id}-label`;
    }
    const listId = `${select.id}-icon-list`;

    const box = document.createElement("div");
    box.className = "acore-icon-select";

    const button = document.createElement("div");
    button.className = "acore-icon-select__button";
    button.tabIndex = 0;
    button.setAttribute("role", "combobox");
    button.setAttribute("aria-haspopup", "listbox");
    button.setAttribute("aria-expanded", "false");
    button.setAttribute("aria-controls", listId);
    const buttonIcons = document.createElement("span");
    buttonIcons.className = "acore-icon-select__icons";
    const buttonText = document.createElement("span");
    button.append(buttonIcons, buttonText);

    const list = document.createElement("ul");
    list.className = "acore-icon-select__list";
    list.id = listId;
    list.hidden = true;
    list.setAttribute("role", "listbox");
    // keeps the focus on the combobox (options, scrollbar, padding), so focusout doesn't close the list
    list.addEventListener("mousedown", (e) => e.preventDefault());
    if (label) {
      button.setAttribute("aria-labelledby", label.id);
      list.setAttribute("aria-labelledby", label.id);
    }

    const items = Array.from(select.options).map((option, index) => {
      const item = document.createElement("li");
      item.id = `${listId}-${index}`;
      item.className = "acore-icon-select__option";
      item.setAttribute("role", "option");
      const icons = document.createElement("span");
      icons.className = "acore-icon-select__icons";
      const text = document.createElement("span");
      text.textContent = option.textContent;
      item.append(icons, text);
      item.addEventListener("mousemove", () => setActive(index));
      item.addEventListener("click", () => {
        choose(index);
        close();
      });
      list.append(item);
      return item;
    });

    let active = -1;
    let typed = "";
    let typedAt = 0;

    select.hidden = true;
    select.after(box);
    box.append(button, list);
    if (label) {
      label.addEventListener("click", (e) => {
        e.preventDefault();
        button.focus();
      });
    }

    // other scripts change the value too (e.g. the 3D viewer), and a reload can restore it
    select.addEventListener("change", refresh);
    window.addEventListener("pageshow", refresh);
    button.addEventListener("click", () => (list.hidden ? open() : close()));
    box.addEventListener("focusout", (e) => {
      if (!box.contains(e.relatedTarget)) {
        close();
      }
    });
    button.addEventListener("keydown", onKeyDown);

    refresh();
    return { refresh };

    function onKeyDown(e) {
      const last = items.length - 1;
      const isOpen = !list.hidden;
      switch (e.key) {
        case "ArrowDown":
          e.preventDefault();
          isOpen ? setActive(Math.min(active + 1, last)) : open();
          return;
        case "ArrowUp":
          e.preventDefault();
          if (isOpen && e.altKey) {
            choose(active);
            close();
          } else {
            isOpen ? setActive(Math.max(active - 1, 0)) : open();
          }
          return;
        case "Home":
          e.preventDefault();
          open(0);
          return;
        case "End":
          e.preventDefault();
          open(last);
          return;
        case "Enter":
        case " ":
          e.preventDefault();
          if (isOpen) {
            choose(active);
            close();
          } else {
            open();
          }
          return;
        case "Escape":
          if (isOpen) {
            e.preventDefault();
            close();
          }
          return;
        case "Tab":
          if (isOpen) {
            choose(active);
            close();
          }
          return;
      }
      if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        typeAhead(e.key);
      }
    }

    function refresh() {
      const icons = Array.from(select.options).map((option) => iconsFor(option).filter(Boolean));
      // options without icons (or with fewer) keep empty slots, so the names stay aligned
      const slots = Math.max(0, ...icons.map((urls) => urls.length));
      items.forEach((item, index) => {
        setIcons(item.firstChild, icons[index], slots);
        item.setAttribute("aria-selected", String(index === select.selectedIndex));
      });
      const selected = select.selectedIndex;
      const selectedIcons = selected >= 0 ? icons[selected] : [];
      setIcons(buttonIcons, selectedIcons, selectedIcons.length);
      buttonText.textContent = selected >= 0 ? select.options[selected].textContent : "";
    }

    function setIcons(container, urls, slots) {
      container.replaceChildren();
      for (let i = 0; i < slots; i++) {
        const img = document.createElement("img");
        img.className = "acore-icon-select__icon";
        img.alt = "";
        img.width = 32;
        img.height = 32;
        if (urls[i]) {
          img.src = urls[i];
        } else {
          img.style.visibility = "hidden";
        }
        container.append(img);
      }
      container.hidden = slots === 0;
    }

    function open(index = select.selectedIndex) {
      // read when opening: at creation the control may not be in the page yet
      list.style.setProperty("--acore-icon-select-backdrop", pageBackground(box));
      list.hidden = false;
      button.setAttribute("aria-expanded", "true");
      setActive(Math.max(index, 0));
    }

    function close() {
      list.hidden = true;
      button.setAttribute("aria-expanded", "false");
      button.removeAttribute("aria-activedescendant");
    }

    function setActive(index) {
      active = index;
      items.forEach((item, i) => item.classList.toggle("is-active", i === index));
      button.setAttribute("aria-activedescendant", items[index].id);
      // scrolls the list only: scrollIntoView would also scroll the page
      const item = items[index];
      if (item.offsetTop < list.scrollTop) {
        list.scrollTop = item.offsetTop;
      } else if (item.offsetTop + item.offsetHeight > list.scrollTop + list.clientHeight) {
        list.scrollTop = item.offsetTop + item.offsetHeight - list.clientHeight;
      }
    }

    function choose(index) {
      if (index >= 0 && index !== select.selectedIndex) {
        select.selectedIndex = index;
        select.dispatchEvent(new Event("change", { bubbles: true }));
      }
      refresh();
    }

    function typeAhead(key) {
      const now = Date.now();
      typed = (now - typedAt > 500 ? "" : typed) + key.toLowerCase();
      typedAt = now;
      const from = list.hidden ? select.selectedIndex : active;
      const order = items.map((_, i) => (from + (typed.length === 1 ? 1 : 0) + i) % items.length);
      const match = order.find((i) => select.options[i].textContent.trim().toLowerCase().startsWith(typed));
      if (match === undefined) {
        return;
      }
      if (list.hidden) {
        choose(match);
      } else {
        setActive(match);
      }
    }
  }

  /** The first non-transparent background behind an element, so a popup over it matches the theme. */
  function pageBackground(element) {
    for (let el = element.parentElement; el; el = el.parentElement) {
      const color = getComputedStyle(el).backgroundColor;
      if (color && !/^(transparent|rgba\(.*,\s*0\))$/.test(color)) {
        return color;
      }
    }
    return "Canvas";
  }

  window.acoreIconSelect = { enhance };

  document.querySelectorAll("select[data-icon-select]").forEach((select) => {
    enhance(select, (option) => (option.dataset.icons || "").split(" "));
  });
})();
