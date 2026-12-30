# To do

## Open Library

- [ ] **Contribute books to Open Library from the app.** Books that aren't in Open Library or Google Books are tagged
  "For Open Library" (the `ol_status = 'todo'` column) and listed on the Books page under "N for Open Library".
  Each book already records what Open Library asks for: title, author, publisher, publish date, place, pages,
  language, format, ISBN, a cover photo and a title-page photo. Still to decide:
  - a "Contribute" button on the book page that opens openlibrary.org/books/add with the details ready to copy,
    or posting through the Open Library API (automatic posting needs an approved bot account);
  - marking a book as done (`ol_status = 'done'`) once it's on Open Library, and linking to its page.
