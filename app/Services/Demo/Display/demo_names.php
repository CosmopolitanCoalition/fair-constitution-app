<?php

/**
 * Name lists for the display-only demo (W-0828). Data only. DemoNames loads this file.
 *
 * Keys are ISO 639-1 codes, the form of jurisdictions.official_languages.
 * A list is common given and family names. A full name is a random pair, so it is not a real
 * person by construction.
 *
 * Shapes:
 *  - 'given' => list of given names, any gender.
 *  - 'given_f' and 'given_m' => given names by gender, for a language whose family name changes
 *    with gender.
 *  - 'family' => list. An entry is one name, or [male form, female form].
 *
 * 'en' is the fallback for a language with no list.
 */

return [
    'en' => [
        'given' => ['Alice', 'Marcus', 'Priya', 'Tomas', 'Ruth', 'Daniel', 'Nadia', 'Owen', 'Grace', 'Ibrahim', 'Clara', 'Victor', 'Esther', 'Leo', 'Maya', 'Samuel', 'Hannah', 'Joseph', 'Lucy', 'Martin', 'Rose', 'Peter', 'Amy', 'Henry'],
        'family' => ['Ashford', 'Bramley', 'Calder', 'Denham', 'Ellery', 'Fairbourne', 'Gale', 'Hollis', 'Ingram', 'Jessop', 'Kettering', 'Larkin', 'Mercer', 'Norwood', 'Oakley', 'Pembroke', 'Radcliffe', 'Shelby', 'Thorne', 'Underwood', 'Whitlock', 'Yardley', 'Barlow', 'Fenwick'],
    ],
    'pl' => [
        'given_f' => ['Anna', 'Maria', 'Katarzyna', 'Małgorzata', 'Agnieszka', 'Barbara', 'Ewa', 'Magdalena', 'Joanna', 'Zofia', 'Alicja', 'Natalia'],
        'given_m' => ['Piotr', 'Krzysztof', 'Tomasz', 'Paweł', 'Michał', 'Marcin', 'Jakub', 'Adam', 'Łukasz', 'Mateusz', 'Wojciech', 'Kacper'],
        'family' => ['Nowak', 'Wójcik', 'Kowalczyk', ['Kamiński', 'Kamińska'], ['Lewandowski', 'Lewandowska'], ['Zieliński', 'Zielińska'], ['Szymański', 'Szymańska'], 'Woźniak', ['Dąbrowski', 'Dąbrowska'], ['Kozłowski', 'Kozłowska'], ['Jankowski', 'Jankowska'], 'Mazur', ['Kwiatkowski', 'Kwiatkowska'], 'Krawczyk', ['Piotrowski', 'Piotrowska'], ['Grabowski', 'Grabowska'], ['Nowakowski', 'Nowakowska'], ['Pawłowski', 'Pawłowska'], ['Michalski', 'Michalska'], 'Wieczorek', ['Jabłoński', 'Jabłońska'], 'Wróbel', ['Majewski', 'Majewska'], ['Olszewski', 'Olszewska']],
    ],
    'de' => [
        'given' => ['Lena', 'Jonas', 'Greta', 'Felix', 'Anja', 'Lukas', 'Heike', 'Stefan', 'Nora', 'Tim', 'Ingrid', 'Kai', 'Sabine', 'Bernd', 'Frieda', 'Ulrich', 'Laura', 'Max', 'Julia', 'Paul', 'Katrin', 'Jan', 'Monika', 'Florian'],
        'family' => ['Müller', 'Schmidt', 'Schneider', 'Fischer', 'Weber', 'Meyer', 'Wagner', 'Becker', 'Schulz', 'Hoffmann', 'Koch', 'Richter', 'Klein', 'Wolf', 'Schröder', 'Neumann', 'Schwarz', 'Braun', 'Zimmermann', 'Krüger', 'Hartmann', 'Lange', 'Werner', 'Lehmann'],
    ],
    'fr' => [
        'given' => ['Camille', 'Étienne', 'Amélie', 'Julien', 'Sylvie', 'Marc', 'Océane', 'Hugo', 'Claire', 'Damien', 'Adèle', 'Rémi', 'Manon', 'Pascal', 'Noémie', 'Cédric', 'Chloé', 'Louis', 'Inès', 'Antoine', 'Juliette', 'Mathieu', 'Léa', 'Nicolas'],
        'family' => ['Martin', 'Bernard', 'Dubois', 'Thomas', 'Robert', 'Richard', 'Petit', 'Durand', 'Leroy', 'Moreau', 'Simon', 'Laurent', 'Lefebvre', 'Michel', 'Garcia', 'David', 'Bertrand', 'Roux', 'Vincent', 'Fournier', 'Morel', 'Girard', 'Bonnet', 'Dupont'],
    ],
    'es' => [
        'given' => ['Lucía', 'Mateo', 'Valentina', 'Santiago', 'Camila', 'Diego', 'Isabela', 'Andrés', 'Rosa', 'Javier', 'Elena', 'Tomás', 'Ana', 'Rafael', 'Marta', 'Emilio', 'Carmen', 'Pablo', 'Sofía', 'Alejandro', 'Paula', 'Daniel', 'Laura', 'Manuel'],
        'family' => ['García', 'Rodríguez', 'González', 'Fernández', 'López', 'Martínez', 'Sánchez', 'Pérez', 'Gómez', 'Martín', 'Jiménez', 'Ruiz', 'Hernández', 'Díaz', 'Moreno', 'Muñoz', 'Álvarez', 'Romero', 'Navarro', 'Torres', 'Domínguez', 'Vázquez', 'Ramos', 'Gil'],
    ],
    'pt' => [
        'given' => ['Beatriz', 'João', 'Mariana', 'Rafael', 'Sofia', 'Tiago', 'Inês', 'Bruno', 'Carla', 'Pedro', 'Helena', 'Miguel', 'Rita', 'André', 'Luísa', 'Nuno', 'Ana', 'Lucas', 'Gabriela', 'Gustavo', 'Juliana', 'Diogo', 'Fernanda', 'Rodrigo'],
        'family' => ['Silva', 'Santos', 'Ferreira', 'Pereira', 'Oliveira', 'Costa', 'Rodrigues', 'Martins', 'Jesus', 'Sousa', 'Fernandes', 'Gonçalves', 'Gomes', 'Lopes', 'Marques', 'Alves', 'Almeida', 'Ribeiro', 'Pinto', 'Carvalho', 'Teixeira', 'Moreira', 'Correia', 'Mendes'],
    ],
    'it' => [
        'given' => ['Giulia', 'Matteo', 'Chiara', 'Lorenzo', 'Elisa', 'Davide', 'Sara', 'Alessio', 'Marta', 'Nicola', 'Fabio', 'Irene', 'Paolo', 'Silvia', 'Enrico', 'Alba', 'Francesca', 'Andrea', 'Valentina', 'Marco', 'Federica', 'Luca', 'Martina', 'Simone'],
        'family' => ['Rossi', 'Russo', 'Ferrari', 'Esposito', 'Bianchi', 'Romano', 'Colombo', 'Ricci', 'Marino', 'Greco', 'Bruno', 'Gallo', 'Conti', 'De Luca', 'Mancini', 'Costa', 'Giordano', 'Rizzo', 'Lombardi', 'Moretti', 'Barbieri', 'Fontana', 'Santoro', 'Mariani'],
    ],
    'nl' => [
        'given' => ['Emma', 'Daan', 'Sophie', 'Lucas', 'Julia', 'Sem', 'Lotte', 'Bram', 'Anouk', 'Thijs', 'Fleur', 'Ruben', 'Sanne', 'Lars', 'Eva', 'Jesse', 'Femke', 'Joris', 'Iris', 'Niels', 'Marloes', 'Pieter', 'Noor', 'Wouter'],
        'family' => ['de Jong', 'Jansen', 'de Vries', 'van den Berg', 'van Dijk', 'Bakker', 'Janssen', 'Visser', 'Smit', 'Meijer', 'de Boer', 'Mulder', 'de Groot', 'Bos', 'Vos', 'Peters', 'Hendriks', 'van Leeuwen', 'Dekker', 'Brouwer', 'de Wit', 'Dijkstra', 'Smits', 'de Graaf'],
    ],
    'ru' => [
        'given_f' => ['Анна', 'Ольга', 'Ирина', 'Наталья', 'Мария', 'Елена', 'Вера', 'Ксения', 'Татьяна', 'Светлана', 'Екатерина', 'Дарья'],
        'given_m' => ['Дмитрий', 'Сергей', 'Павел', 'Игорь', 'Артём', 'Никита', 'Роман', 'Борис', 'Алексей', 'Андрей', 'Михаил', 'Иван'],
        'family' => [['Иванов', 'Иванова'], ['Смирнов', 'Смирнова'], ['Кузнецов', 'Кузнецова'], ['Попов', 'Попова'], ['Васильев', 'Васильева'], ['Петров', 'Петрова'], ['Соколов', 'Соколова'], ['Михайлов', 'Михайлова'], ['Новиков', 'Новикова'], ['Фёдоров', 'Фёдорова'], ['Морозов', 'Морозова'], ['Волков', 'Волкова'], ['Алексеев', 'Алексеева'], ['Лебедев', 'Лебедева'], ['Семёнов', 'Семёнова'], ['Егоров', 'Егорова'], ['Павлов', 'Павлова'], ['Козлов', 'Козлова'], ['Степанов', 'Степанова'], ['Николаев', 'Николаева'], ['Орлов', 'Орлова'], ['Андреев', 'Андреева'], ['Макаров', 'Макарова'], ['Никитин', 'Никитина']],
    ],
    'uk' => [
        'given_f' => ['Олена', 'Наталія', 'Оксана', 'Ірина', 'Тетяна', 'Юлія', 'Марія', 'Катерина', 'Анна', 'Світлана', 'Софія', 'Людмила'],
        'given_m' => ['Олександр', 'Андрій', 'Сергій', 'Дмитро', 'Іван', 'Михайло', 'Володимир', 'Тарас', 'Богдан', 'Василь', 'Юрій', 'Максим'],
        'family' => ['Мельник', 'Шевчук', 'Бойко', 'Коваленко', 'Бондаренко', 'Ткаченко', 'Кравченко', 'Олійник', 'Шевченко', 'Коваль', 'Поліщук', 'Бондар', 'Ткачук', 'Марченко', 'Мороз', 'Лисенко', 'Руденко', 'Савчук', 'Петренко', 'Кравчук', 'Клименко', 'Павленко', 'Савченко', 'Іваненко'],
    ],
    'tr' => [
        'given' => ['Ayşe', 'Mehmet', 'Fatma', 'Mustafa', 'Emine', 'Ahmet', 'Zeynep', 'Ali', 'Elif', 'Hüseyin', 'Hatice', 'Hasan', 'Merve', 'İbrahim', 'Esra', 'Murat', 'Selin', 'Emre', 'Derya', 'Burak', 'Gül', 'Can', 'Deniz', 'Kemal'],
        'family' => ['Yılmaz', 'Kaya', 'Demir', 'Şahin', 'Çelik', 'Yıldız', 'Yıldırım', 'Öztürk', 'Aydın', 'Özdemir', 'Arslan', 'Doğan', 'Kılıç', 'Aslan', 'Çetin', 'Kara', 'Koç', 'Kurt', 'Özkan', 'Şimşek', 'Polat', 'Erdem', 'Korkmaz', 'Güneş'],
    ],
    'ar' => [
        'given' => ['ليلى', 'عمر', 'فاطمة', 'يوسف', 'مريم', 'حسن', 'نور', 'خالد', 'زينب', 'طارق', 'سلمى', 'أحمد', 'هدى', 'ياسين', 'رنا', 'كريم', 'سارة', 'محمد', 'أمل', 'علي', 'دينا', 'سامي', 'ريم', 'ماجد'],
        'family' => ['الحسيني', 'المنصوري', 'الخالدي', 'الرشيد', 'السالم', 'الفارسي', 'الجابري', 'النعيمي', 'العمري', 'الشامي', 'البكري', 'الزهراني', 'الحداد', 'النجار', 'العلي', 'السعدي', 'الأنصاري', 'الحلبي', 'المصري', 'القاسم', 'الخطيب', 'الطحان', 'البدوي', 'الصالح'],
    ],
    'hi' => [
        'given' => ['आरव', 'दीया', 'विहान', 'अनन्या', 'कबीर', 'सान्वी', 'अर्जुन', 'मीरा', 'रोहन', 'ईशा', 'आदित्य', 'नेहा', 'कार्तिक', 'प्रिया', 'देव', 'रिया', 'अमित', 'पूजा', 'राहुल', 'सुनीता', 'विक्रम', 'कविता', 'संजय', 'अंजलि'],
        'family' => ['अग्रवाल', 'बनर्जी', 'चौहान', 'देसाई', 'गुप्ता', 'जोशी', 'कपूर', 'मेहता', 'नायर', 'पटेल', 'राव', 'शर्मा', 'वर्मा', 'सिंह', 'यादव', 'मिश्रा', 'तिवारी', 'पांडे', 'कुमार', 'श्रीवास्तव', 'सक्सेना', 'त्रिपाठी', 'भट्ट', 'ठाकुर'],
    ],
    'bn' => [
        'given' => ['রাহুল', 'তানিয়া', 'সাইফ', 'নুসরাত', 'আরিফ', 'মিতা', 'শুভ', 'ফারিয়া', 'রিয়াদ', 'অন্তরা', 'জাহিদ', 'সুমি', 'নাঈম', 'রুবি', 'তুহিন', 'শিরিন', 'সজীব', 'নাদিয়া', 'ইমরান', 'পূজা', 'অনিক', 'সাদিয়া', 'রাকিব', 'মৌমিতা'],
        'family' => ['আহমেদ', 'বিশ্বাস', 'চৌধুরী', 'দাস', 'গোস্বামী', 'হক', 'ইসলাম', 'খান', 'মণ্ডল', 'রহমান', 'সরকার', 'সেন', 'হোসেন', 'আলী', 'রায়', 'ঘোষ', 'দত্ত', 'বসু', 'মিয়া', 'পাল', 'শেখ', 'সাহা', 'ভট্টাচার্য', 'মজুমদার'],
    ],
    'id' => [
        'given' => ['Putri', 'Bayu', 'Sari', 'Agus', 'Dewi', 'Eko', 'Ratna', 'Joko', 'Indah', 'Rizki', 'Wulan', 'Hendra', 'Ayu', 'Slamet', 'Rina', 'Yusuf', 'Fitri', 'Andi', 'Nur', 'Dimas', 'Siti', 'Budi', 'Maya', 'Arif'],
        'family' => ['Anggraini', 'Budiman', 'Cahyono', 'Halim', 'Kusuma', 'Lestari', 'Nugroho', 'Pratama', 'Rahayu', 'Santoso', 'Utami', 'Wijaya', 'Setiawan', 'Hidayat', 'Saputra', 'Susanto', 'Wibowo', 'Gunawan', 'Hakim', 'Purnomo', 'Siregar', 'Sitompul', 'Harahap', 'Firmansyah'],
    ],
    'sw' => [
        'given' => ['Amani', 'Baraka', 'Zuri', 'Juma', 'Neema', 'Kito', 'Imani', 'Bakari', 'Asha', 'Jabari', 'Halima', 'Simba', 'Zawadi', 'Rafiki', 'Subira', 'Tumaini', 'Rehema', 'Hamisi', 'Mwanaisha', 'Omari', 'Saida', 'Hassani', 'Upendo', 'Shabani'],
        'family' => ['Abdalla', 'Chege', 'Kamau', 'Kimani', 'Mwangi', 'Njoroge', 'Ochieng', 'Odhiambo', 'Omondi', 'Wanjiru', 'Mutiso', 'Kilonzo', 'Mohamedi', 'Salim', 'Mrisho', 'Massawe', 'Mushi', 'Mollel', 'Komba', 'Haji', 'Mbwana', 'Kassim', 'Lyimo', 'Shirima'],
    ],
    'zh' => [
        'given' => ['伟', '芳', '娜', '强', '敏', '磊', '静', '军', '洋', '燕', '涛', '丽', '子轩', '欣怡', '浩然', '雨桐', '俊杰', '梓涵', '宇航', '思琪', '志明', '晓燕', '建华', '佳怡'],
        'family' => ['王', '李', '张', '刘', '陈', '杨', '黄', '赵', '周', '吴', '徐', '孙', '胡', '朱', '高', '林', '何', '郭', '马', '罗', '梁', '宋', '郑', '谢'],
    ],
    'ko' => [
        'given' => ['민준', '서연', '지훈', '서윤', '도윤', '지우', '하준', '하은', '시우', '수아', '예준', '지민', '현우', '유진', '준서', '채원', '건우', '다은', '우진', '소윤', '선우', '예린', '민재', '은서'],
        'family' => ['김', '이', '박', '최', '정', '강', '조', '윤', '장', '임', '한', '오', '서', '신', '권', '황', '안', '송', '류', '전', '홍', '고', '문', '양'],
    ],
    'ja' => [
        'given' => ['陽菜', '翔太', '結衣', '蓮', '葵', '大翔', 'さくら', '悠真', '美咲', '健二', '彩', '拓海', '真央', '颯太', '美優', '優斗', '凛', '湊', '莉子', '大輝', '千尋', '陸', '花子', '和也'],
        'family' => ['佐藤', '鈴木', '高橋', '田中', '伊藤', '渡辺', '山本', '中村', '小林', '加藤', '吉田', '山田', '佐々木', '山口', '松本', '井上', '木村', '林', '斎藤', '清水', '山崎', '森', '池田', '橋本'],
    ],
    'vi' => [
        'given' => ['An', 'Bình', 'Châu', 'Dũng', 'Hà', 'Hải', 'Hằng', 'Hùng', 'Hương', 'Khánh', 'Lan', 'Linh', 'Long', 'Ngân', 'Minh', 'Nam', 'Ngọc', 'Phong', 'Phương', 'Quân', 'Thảo', 'Trang', 'Tuấn', 'Vy'],
        'family' => ['Nguyễn', 'Trần', 'Lê', 'Phạm', 'Hoàng', 'Huỳnh', 'Phan', 'Vũ', 'Võ', 'Đặng', 'Bùi', 'Đỗ', 'Hồ', 'Ngô', 'Dương', 'Lý', 'Đinh', 'Đoàn', 'Trịnh', 'Lâm', 'Mai', 'Tô', 'Cao', 'Lương'],
    ],
    'th' => [
        'given' => ['สมชาย', 'สมศรี', 'ประเสริฐ', 'มาลี', 'วิชัย', 'สุดา', 'อนุชา', 'นภา', 'ธนา', 'กมล', 'ศิริพร', 'ปิยะ', 'อรุณ', 'จันทร์เพ็ญ', 'ชัยวัฒน์', 'พิมพ์ชนก', 'สุรชัย', 'วรรณา', 'กิตติ', 'รัตนา', 'ณัฐพล', 'ปวีณา', 'ธีรพงษ์', 'อัมพร'],
        'family' => ['ศรีสุข', 'วงศ์ใหญ่', 'แสงทอง', 'บุญมา', 'ทองดี', 'สุขสวัสดิ์', 'รักไทย', 'จันทร์แก้ว', 'พรหมมา', 'ศรีวงศ์', 'แก้วมณี', 'ทองคำ', 'สมบูรณ์', 'มีสุข', 'บุญเรือง', 'ใจดี', 'กิตติวงศ์', 'รุ่งเรือง', 'สายทอง', 'เพชรรัตน์', 'อินทร์แก้ว', 'ชัยมงคล', 'ศักดิ์สิทธิ์', 'พูลสวัสดิ์'],
    ],
    'el' => [
        'given_f' => ['Μαρία', 'Ελένη', 'Αικατερίνη', 'Βασιλική', 'Σοφία', 'Αγγελική', 'Γεωργία', 'Δήμητρα', 'Κωνσταντίνα', 'Ειρήνη', 'Παναγιώτα', 'Χριστίνα'],
        'given_m' => ['Γιώργος', 'Δημήτρης', 'Νίκος', 'Κώστας', 'Γιάννης', 'Παναγιώτης', 'Βασίλης', 'Χρήστος', 'Αθανάσιος', 'Μιχάλης', 'Ευάγγελος', 'Σπύρος'],
        'family' => [['Παπαδόπουλος', 'Παπαδοπούλου'], ['Παπαδάκης', 'Παπαδάκη'], 'Γεωργίου', 'Οικονόμου', 'Νικολάου', 'Βασιλείου', ['Παππάς', 'Παππά'], ['Μακρής', 'Μακρή'], 'Αθανασίου', 'Ιωάννου', 'Δημητρίου', 'Κωνσταντίνου', 'Αντωνίου', 'Παπαγεωργίου', 'Χριστοδούλου', ['Πετρόπουλος', 'Πετροπούλου'], 'Αλεξίου', ['Καραγιάννης', 'Καραγιάννη'], ['Μαυρίδης', 'Μαυρίδου'], ['Λαμπρόπουλος', 'Λαμπροπούλου'], ['Σταυρόπουλος', 'Σταυροπούλου'], ['Κωστόπουλος', 'Κωστοπούλου'], ['Παναγιωτόπουλος', 'Παναγιωτοπούλου'], 'Ζαχαρίου'],
    ],
    'sv' => [
        'given' => ['Anna', 'Erik', 'Maria', 'Lars', 'Karin', 'Johan', 'Sara', 'Anders', 'Emma', 'Per', 'Elin', 'Karl', 'Ingrid', 'Nils', 'Linnea', 'Oskar', 'Maja', 'Gustav', 'Elsa', 'Viktor', 'Astrid', 'Axel', 'Frida', 'Henrik'],
        'family' => ['Andersson', 'Johansson', 'Karlsson', 'Nilsson', 'Eriksson', 'Larsson', 'Olsson', 'Persson', 'Svensson', 'Gustafsson', 'Pettersson', 'Jonsson', 'Jansson', 'Hansson', 'Bengtsson', 'Jönsson', 'Lindberg', 'Jakobsson', 'Magnusson', 'Lindström', 'Olofsson', 'Lindqvist', 'Lindgren', 'Berg'],
    ],
    'cs' => [
        'given_f' => ['Jana', 'Eva', 'Hana', 'Anna', 'Lenka', 'Kateřina', 'Lucie', 'Věra', 'Alena', 'Petra', 'Tereza', 'Markéta'],
        'given_m' => ['Jiří', 'Jan', 'Petr', 'Josef', 'Pavel', 'Martin', 'Tomáš', 'Jaroslav', 'Miroslav', 'Zdeněk', 'Václav', 'Michal'],
        'family' => [['Novák', 'Nováková'], ['Svoboda', 'Svobodová'], ['Novotný', 'Novotná'], ['Dvořák', 'Dvořáková'], ['Černý', 'Černá'], ['Procházka', 'Procházková'], ['Kučera', 'Kučerová'], ['Veselý', 'Veselá'], ['Horák', 'Horáková'], ['Němec', 'Němcová'], ['Marek', 'Marková'], ['Pospíšil', 'Pospíšilová'], ['Pokorný', 'Pokorná'], ['Hájek', 'Hájková'], ['Král', 'Králová'], ['Jelínek', 'Jelínková'], ['Růžička', 'Růžičková'], ['Beneš', 'Benešová'], ['Fiala', 'Fialová'], ['Sedláček', 'Sedláčková'], ['Doležal', 'Doležalová'], ['Šťastný', 'Šťastná'], ['Kolář', 'Kolářová'], ['Čermák', 'Čermáková']],
    ],
    'ro' => [
        'given' => ['Maria', 'Andrei', 'Elena', 'Alexandru', 'Ioana', 'Mihai', 'Ana', 'Ion', 'Gabriela', 'Florin', 'Cristina', 'Adrian', 'Mihaela', 'Daniel', 'Andreea', 'Bogdan', 'Simona', 'Cătălin', 'Raluca', 'Vlad', 'Irina', 'Sorin', 'Diana', 'Ovidiu'],
        'family' => ['Popescu', 'Ionescu', 'Popa', 'Pop', 'Radu', 'Dumitru', 'Stan', 'Stoica', 'Gheorghe', 'Matei', 'Ciobanu', 'Rusu', 'Munteanu', 'Constantin', 'Mihăilă', 'Lazăr', 'Moldovan', 'Florea', 'Dinu', 'Barbu', 'Nistor', 'Tudor', 'Ene', 'Marin'],
    ],
    'hu' => [
        'given' => ['Mária', 'László', 'Erzsébet', 'István', 'Katalin', 'József', 'Ilona', 'János', 'Éva', 'Zoltán', 'Anna', 'Sándor', 'Zsuzsanna', 'Gábor', 'Judit', 'Ferenc', 'Ágnes', 'Attila', 'Eszter', 'Péter', 'Réka', 'Tamás', 'Krisztina', 'Balázs'],
        'family' => ['Nagy', 'Kovács', 'Tóth', 'Szabó', 'Horváth', 'Varga', 'Kiss', 'Molnár', 'Németh', 'Farkas', 'Balogh', 'Papp', 'Takács', 'Juhász', 'Lakatos', 'Mészáros', 'Oláh', 'Gál', 'Rácz', 'Fekete', 'Szilágyi', 'Török', 'Fehér', 'Vass'],
    ],
    'fa' => [
        'given' => ['مریم', 'علی', 'زهرا', 'محمد', 'فاطمه', 'حسین', 'سارا', 'رضا', 'نرگس', 'مهدی', 'لیلا', 'امیر', 'شیرین', 'حمید', 'پریسا', 'بهرام', 'نسرین', 'کاوه', 'مینا', 'داریوش', 'آزاده', 'سیاوش', 'رؤیا', 'فرهاد'],
        'family' => ['محمدی', 'حسینی', 'احمدی', 'رضایی', 'موسوی', 'کریمی', 'جعفری', 'صادقی', 'رحیمی', 'کاظمی', 'هاشمی', 'قاسمی', 'نوری', 'عباسی', 'اکبری', 'تهرانی', 'شیرازی', 'اصفهانی', 'نجفی', 'یزدانی', 'مرادی', 'سلطانی', 'رستمی', 'فرهادی'],
    ],
    'ur' => [
        'given' => ['عائشہ', 'احمد', 'فاطمہ', 'علی', 'زینب', 'عمر', 'مریم', 'حسن', 'صبا', 'بلال', 'حنا', 'عثمان', 'سارہ', 'حمزہ', 'نادیہ', 'فیصل', 'رابعہ', 'کامران', 'سمیرا', 'دانیال', 'آمنہ', 'شاہد', 'ثنا', 'طارق'],
        'family' => ['خان', 'ملک', 'چوہدری', 'شیخ', 'قریشی', 'بٹ', 'مرزا', 'راجپوت', 'اعوان', 'صدیقی', 'انصاری', 'ہاشمی', 'رضوی', 'جعفری', 'بخاری', 'گیلانی', 'عباسی', 'نقوی', 'فاروقی', 'کیانی', 'ستی', 'اقبال', 'حسین', 'یوسف'],
    ],
    'tl' => [
        'given' => ['Maria', 'Jose', 'Ana', 'Juan', 'Rosa', 'Mark', 'Grace', 'John', 'Joy', 'Paolo', 'Liza', 'Carlo', 'Cristina', 'Ramon', 'Marites', 'Miguel', 'Angelica', 'Rafael', 'Jasmine', 'Andres', 'Marilou', 'Jericho', 'Divina', 'Rodel'],
        'family' => ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Ocampo', 'Garcia', 'Mendoza', 'Torres', 'Tomas', 'Andrada', 'Castillo', 'Flores', 'Villanueva', 'Ramos', 'Castro', 'Rivera', 'Dizon', 'Navarro', 'Salazar', 'Mercado', 'Agustin', 'Manalo', 'Pascual', 'Dela Cruz'],
    ],
];
