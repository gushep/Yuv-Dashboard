/*
 * Fotos de perfil nas telas: onde o Metrics mostra as iniciais de uma pessoa, mostra a foto quando ela existe.
 * O mapa nome → foto (window.USER_AVATARS) vem do servidor (User::avatarMap), com o nome no Metrics e o nome da pessoa
 * vinculada no Monday. A chave é o nome sem acento, em minúsculas e com espaços simples, igual à User::nameKey.
 */
window.Avatars = (() => {
  const key = name => String(name || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim().replace(/\s+/g, ' ');
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char]));

  /** Endereço da foto da pessoa, ou null. */
  function url(name) {
    return (window.USER_AVATARS || {})[key(name)] || null;
  }

  /** Conteúdo do círculo de avatar: a foto quando existe; senão as iniciais informadas (já calculadas pela tela). */
  function inner(name, initials) {
    const photo = url(name);
    return photo ? `<img class="av-photo" src="${escape(photo)}" alt="" loading="lazy">` : escape(initials);
  }

  return {url, inner};
})();
