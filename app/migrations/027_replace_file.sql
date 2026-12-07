-- An upload that replaces a book's file (Replace EPUB) names the book here.
ALTER TABLE upload ADD COLUMN replace_book_id TEXT;
